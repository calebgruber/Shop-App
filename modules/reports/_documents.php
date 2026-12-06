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
        'rental-receipt' => 'Rental receipt', 'report' => 'Report',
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
    if ($kind === 'report') {
        return ['styles' => ['font' => 'sans-serif', 'size' => 10, 'accent' => '#1f3a5f', 'align' => 'left',
            'reference_widths' => [25, 25, 20, 15, 15], 'column_widths' => [35, 25, 20, 20]] + document_style_defaults(true),
            'blocks' => [
                ['type' => 'heading', 'text' => '{{show}}', 'sizing' => document_block_defaults()],
                ['type' => 'details', 'text' => ''],
                ['type' => 'items', 'text' => 'Results'],
                ['type' => 'totals', 'text' => ''],
            ]];
    }
    $title = document_kinds()[$kind] ?? 'Document';
    $note = match ($kind) {
        'invoice' => 'Rental line summary only; taxes, payment terms and invoice numbering are not calculated.',
        'rental-receipt' => 'Rental equipment receipt. This is not proof of payment.',
        'prep-receipt', 'pick-receipt', 'dispatch-receipt', 'return-receipt', 'qc-receipt' => 'Recorded equipment operation receipt.',
        default => 'Equipment quantities include all planned units.',
    };
    return ['styles' => ['font' => 'sans-serif', 'size' => 10, 'accent' => '#1f3a5f', 'align' => 'left'] + document_style_defaults(true),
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
        'alternate_background' => $modern ? '#f8f9fa' : '#f3f6fa', 'category_background' => $modern ? '#f3f4f6' : '#f0f2f5',
        'category_color' => $modern ? '#1f2937' : '#066fd1', 'table_header_background' => '#ffffff',
        'table_header_color' => '#182433',
        'header_box' => false, 'header_background' => $modern ? '#ffffff' : '#edf4fc', 'header_color' => $modern ? '#111827' : '#066fd1',
        'header_style' => 'classic', 'show_logo' => false, 'logo_position' => 'left', 'logo_height' => 48,
        'table_header_mode' => 'auto', 'show_categories' => true,
        'column_labels' => ['Equipment', 'Total qty', 'Unit cost', 'Line total'],
        'reference_labels' => ['Line', 'ITEM', 'Description', 'Qty.', 'Item Cost'],
        'show_deltas' => true, 'highlight_changes' => $modern, 'increase_color' => '#2fb344', 'decrease_color' => '#d63939',
        'show_notes' => $modern, 'notes_column' => false, 'highlight_notes' => $modern, 'note_color' => '#206bc4',
        'show_required' => false, 'show_spare' => false, 'show_quantity' => true,
        'equipment_column_order' => [], 'report_column_order' => [],
    ];
}

/** Simplified header presets; classic keeps the original markup for both layouts. */
function document_header_styles(): array
{
    return ['classic' => 'Classic', 'minimal' => 'Minimal', 'band' => 'Colour band', 'split' => 'Split', 'centered' => 'Centered'];
}

/**
 * Explicitly applied layouts; existing templates never acquire a composition implicitly.
 * Each layout is a complete, deterministic recipe: applying it (again, or after another layout) always produces
 * the same styles, block order, summary widths and header positions. Palettes are neutral (near-black text, grey
 * hairlines, white table headers, light grey category rows) with one restrained accent used for table titles.
 */
function document_appearance_presets(): array
{
    $el = static fn (string $key, int $x, int $y, int $w, string $align = 'left', int $size = 0, bool $bold = false, bool $hidden = false)
        => ['key' => $key, 'x' => $x, 'y' => $y, 'w' => $w, 'align' => $align, 'size' => $size, 'bold' => $bold, 'hidden' => $hidden];
    // [name, description, accent, font, header style, table layout, cell padding, alternate rows, order, heading height, elements, details width, totals width]
    $layouts = [
        'ocean' => ['Dispatch strip', 'Three-column masthead: business left, show centred, title and totals right; metadata above a compact table.',
            '#1f3a5f', 'sans-serif', 'minimal', 'reference', 4, true, ['heading', 'details', 'barcode', 'items', 'totals', 'text', 'signature'], 84, [
                $el('business', 0, 0, 34, 'left', 0, true), $el('show', 35, 0, 30, 'center', 11, true), $el('title', 66, 0, 34, 'right', 14, true),
                $el('address', 0, 22, 34), $el('dates', 35, 26, 30, 'center'), $el('total_quantity', 66, 34, 34, 'right'), $el('line_total', 66, 54, 34, 'right'),
                $el('logo', 0, 58, 30), $el('contact', 35, 50, 30, 'center', 0, false, true), $el('reference', 0, 82, 60, 'left', 0, false, true)], 100, 100],
        'midnight' => ['Summary first', 'Title and show at left, business at right; the quantity summary leads into the table, metadata follows it.',
            '#1f2937', 'sans-serif', 'minimal', 'reference', 5, true, ['heading', 'totals', 'items', 'details', 'barcode', 'text', 'signature'], 92, [
                $el('business', 62, 0, 38, 'right', 0, true), $el('show', 0, 34, 60, 'left', 11), $el('title', 0, 0, 60, 'left', 15, true),
                $el('address', 62, 20, 38, 'right'), $el('dates', 0, 56, 60), $el('logo', 62, 58, 38, 'right'),
                $el('contact', 0, 78, 60, 'left', 0, false, true), $el('reference', 62, 82, 38, 'right', 0, false, true),
                $el('total_quantity', 0, 80, 30, 'left', 0, false, true), $el('line_total', 30, 80, 30, 'left', 0, false, true)], 100, 100],
        'forest' => ['Field checklist', 'Title and show at left, business at right; signature and narrow metadata precede a classic stacked checklist.',
            '#2f4f3e', 'sans-serif', 'split', 'legacy', 6, false, ['heading', 'details', 'signature', 'items', 'totals', 'barcode', 'text'], 80, [
                $el('business', 60, 0, 40, 'right', 0, true), $el('show', 0, 36, 56, 'left', 11, true), $el('title', 0, 0, 56, 'left', 14, true),
                $el('address', 60, 22, 40, 'right'), $el('dates', 0, 62, 56), $el('logo', 60, 62, 40, 'right'),
                $el('contact', 0, 80, 56, 'left', 0, false, true), $el('reference', 60, 84, 40, 'right', 0, false, true),
                $el('total_quantity', 0, 84, 30, 'left', 0, false, true), $el('line_total', 30, 84, 30, 'left', 0, false, true)], 70, 100],
        'terracotta' => ['Cover masthead', 'Business and reference on a top line, centred title and show beneath; barcode leads into a spacious table.',
            '#6b4a3a', 'serif', 'centered', 'legacy', 7, false, ['heading', 'barcode', 'details', 'items', 'text', 'signature', 'totals'], 124, [
                $el('business', 0, 0, 48, 'left', 0, true), $el('show', 10, 62, 80, 'center', 11), $el('title', 10, 42, 80, 'center', 16, true),
                $el('address', 0, 13, 48), $el('reference', 52, 0, 48, 'right'), $el('dates', 10, 80, 80, 'center'), $el('logo', 52, 13, 48, 'right'),
                $el('contact', 0, 90, 40, 'left', 0, false, true), $el('total_quantity', 60, 90, 20, 'right', 0, false, true), $el('line_total', 80, 90, 20, 'right', 0, false, true)], 100, 60],
        'slate' => ['Compact ledger', 'Single-line masthead with dates and reference beneath; narrow metadata and summary above a dense numbered ledger.',
            '#475569', 'sans-serif', 'minimal', 'reference', 2, true, ['heading', 'details', 'totals', 'items', 'signature', 'text', 'barcode'], 56, [
                $el('business', 70, 6, 30, 'right', 0, true), $el('show', 36, 6, 34, 'left', 10, true), $el('title', 0, 0, 36, 'left', 13, true),
                $el('dates', 36, 52, 34), $el('reference', 70, 52, 30, 'right'), $el('address', 0, 52, 36, 'left', 0, false, true),
                $el('logo', 0, 0, 20, 'left', 0, false, true), $el('contact', 36, 80, 34, 'left', 0, false, true),
                $el('total_quantity', 70, 80, 15, 'right', 0, false, true), $el('line_total', 85, 80, 15, 'right', 0, false, true)], 60, 40],
        'plum' => ['Centered certificate', 'Fully centred business, title, show and dates; the acceptance signature sits directly below the heading.',
            '#3f3a5a', 'serif', 'centered', 'legacy', 6, false, ['heading', 'signature', 'details', 'items', 'barcode', 'totals', 'text'], 128, [
                $el('business', 10, 0, 80, 'center', 0, true), $el('show', 10, 60, 80, 'center', 11), $el('title', 10, 38, 80, 'center', 16, true),
                $el('address', 10, 12, 80, 'center'), $el('dates', 10, 78, 80, 'center'), $el('logo', 0, 0, 20, 'left'),
                $el('contact', 10, 90, 80, 'center', 0, false, true), $el('reference', 80, 0, 20, 'right', 0, false, true),
                $el('total_quantity', 0, 90, 30, 'left', 0, false, true), $el('line_total', 70, 90, 30, 'right', 0, false, true)], 80, 80],
        'amber' => ['Picking ticket', 'Title and show stacked at left for quick scanning; barcode and summary above compact picking rows.',
            '#7a5c1e', 'sans-serif', 'minimal', 'reference', 3, true, ['heading', 'barcode', 'totals', 'items', 'signature', 'details', 'text'], 88, [
                $el('business', 64, 0, 36, 'right', 0, true), $el('show', 0, 30, 60, 'left', 12, true), $el('title', 0, 0, 60, 'left', 15, true),
                $el('address', 64, 20, 36, 'right'), $el('dates', 0, 56, 60), $el('reference', 64, 62, 36, 'right'),
                $el('logo', 64, 80, 36, 'right', 0, false, true), $el('contact', 0, 80, 60, 'left', 0, false, true),
                $el('total_quantity', 0, 84, 30, 'left', 0, false, true), $el('line_total', 30, 84, 30, 'left', 0, false, true)], 55, 100],
        'teal' => ['Handover record', 'Business and title at left, show, dates and contact at right; the table comes first and acceptance follows.',
            '#24524f', 'sans-serif', 'split', 'legacy', 6, false, ['heading', 'items', 'details', 'signature', 'totals', 'text', 'barcode'], 96, [
                $el('business', 0, 0, 50, 'left', 0, true), $el('show', 55, 0, 45, 'right', 11, true), $el('title', 0, 54, 50, 'left', 15, true),
                $el('address', 0, 18, 50), $el('dates', 55, 22, 45, 'right'), $el('contact', 55, 42, 45, 'right'), $el('total_quantity', 55, 64, 45, 'right'),
                $el('line_total', 55, 80, 45, 'right'), $el('logo', 0, 80, 30, 'left', 0, false, true), $el('reference', 0, 90, 50, 'left', 0, false, true)], 100, 70],
        'monochrome' => ['Audit register', 'Full-width title over a business / show row; summary and barcode open a dense ledger closed by reference and signature.',
            '#111111', 'sans-serif', 'classic', 'reference', 2, false, ['heading', 'totals', 'barcode', 'items', 'text', 'details', 'signature'], 84, [
                $el('business', 0, 34, 45, 'left', 0, true), $el('show', 55, 34, 45, 'right', 11, true), $el('title', 0, 0, 100, 'left', 14, true),
                $el('address', 0, 54, 45), $el('reference', 55, 56, 45, 'right'), $el('dates', 55, 76, 45, 'right'),
                $el('logo', 70, 0, 30, 'right', 0, false, true), $el('contact', 0, 84, 45, 'left', 0, false, true),
                $el('total_quantity', 0, 90, 20, 'left', 0, false, true), $el('line_total', 20, 90, 20, 'left', 0, false, true)], 100, 50],
        'paper' => ['Editorial sheet', 'Business column at left, show and title set at right; a notes paragraph and metadata introduce the equipment.',
            '#4a4036', 'serif', 'split', 'legacy', 7, false, ['heading', 'text', 'details', 'items', 'totals', 'signature', 'barcode'], 108, [
                $el('business', 0, 0, 36, 'left', 0, true), $el('show', 42, 0, 58, 'left', 11), $el('title', 42, 20, 58, 'left', 16, true),
                $el('address', 0, 16, 36), $el('dates', 42, 48, 58), $el('logo', 0, 56, 36),
                $el('contact', 42, 66, 58, 'left', 0, false, true), $el('reference', 42, 84, 58, 'left', 0, false, true),
                $el('total_quantity', 0, 88, 18, 'left', 0, false, true), $el('line_total', 18, 88, 18, 'left', 0, false, true)], 70, 100],
    ];
    $presets = [];
    foreach ($layouts as $key => [$name, $description, $accent, $font, $style, $table, $padding, $alternate, $order, $height, $elements, $detailsWidth, $totalsWidth]) {
        $presets[$key] = ['name' => $name, 'description' => $description, 'styles' => [
            'accent' => $accent, 'font' => $font, 'size' => 10, 'align' => 'left', 'header_style' => $style, 'layout' => $table,
            'header_color' => '#111827', 'header_background' => '#ffffff', 'header_box' => false,
            'table_header_background' => '#ffffff', 'table_header_color' => '#111827',
            'category_background' => '#f3f4f6', 'category_color' => '#1f2937',
            'row_background' => '#ffffff', 'alternate_rows' => $alternate, 'alternate_background' => '#f8f9fa',
            'cell_padding' => $padding, 'cell_spacing' => 0,
        ], 'composition' => ['order' => $order, 'heading' => ['height' => $height, 'elements' => $elements],
            'widths' => ['details' => $detailsWidth, 'totals' => $totalsWidth]]];
    }
    return $presets;
}

/** Block types offered by the editor palette. */
function document_block_types(): array
{
    return ['heading' => 'Header', 'text' => 'Text', 'details' => 'Show details', 'barcode' => 'Show barcode', 'items' => 'Equipment table',
        'totals' => 'Totals', 'signature' => 'Signature', 'logo' => 'Logo', 'spacer' => 'Spacer'];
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
    foreach (['alternate_rows', 'header_box', 'show_logo', 'show_categories', 'show_deltas', 'highlight_changes', 'show_notes', 'notes_column', 'highlight_notes', 'show_required', 'show_spare', 'show_quantity'] as $field) {
        if (!is_bool($extra[$field])) {
            throw new InvalidArgumentException('On/off options must be true or false.');
        }
        foreach (['equipment_column_order', 'report_column_order'] as $field) {
            $order = $extra[$field];
            if (!is_array($order) || !array_is_list($order) || count($order) > 80) {
                throw new InvalidArgumentException('Invalid column order.');
            }
            $seen = [];
            foreach ($order as $key) {
                if (!is_string($key) || !preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/D', $key) || isset($seen[$key])
                    || ($field === 'equipment_column_order' && !in_array($key, document_equipment_column_ids(), true))) {
                    throw new InvalidArgumentException('Unsupported or repeated column key.');
                }
                $seen[$key] = true;
            }
        }
    }
    if (!is_string($extra['header_style']) || !isset(document_header_styles()[$extra['header_style']])
        || !in_array($extra['logo_position'], ['left', 'center', 'right'], true)
        || !in_array($extra['table_header_mode'], ['auto', 'repeat', 'top', 'hidden'], true)) {
        throw new InvalidArgumentException('Choose a supported header style, logo position and table header placement.');
    }
    $extra['logo_height'] = document_number($extra['logo_height'], 16, 160);
    foreach (['column_labels' => 4, 'reference_labels' => 5] as $field => $count) {
        $labels = $extra[$field];
        if (!is_array($labels) || !array_is_list($labels) || count($labels) !== $count) {
            throw new InvalidArgumentException('Provide every column heading.');
        }
        foreach ($labels as $label) {
            if (!is_string($label) || mb_strlen($label) > 40 || preg_match('/[\x00-\x1F\x7F]/', $label)) {
                throw new InvalidArgumentException('Column headings are limited to 40 characters on one line.');
            }
        }
    }
    foreach (['row_background', 'alternate_background', 'category_background', 'category_color', 'table_header_background', 'table_header_color', 'header_background', 'header_color', 'increase_color', 'decrease_color', 'note_color'] as $field) {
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
        if (!is_array($block) || !is_string($block['type'] ?? null) || !isset(document_block_types()[$block['type']])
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
function document_row_details(array $row, bool $breakdown = false): array
{
    $code = (string) ($row['category_code'] ?? '');
    $extra = $breakdown && ($row['quantity_breakdown'] ?? '') !== '' ? [(string) $row['quantity_breakdown']] : [];
    return array_merge($code !== '' ? [$code] : [], $extra, array_map('strval', $row['details'] ?? []));
}

/** Rendered description lines; the order-line note is appended only when the template shows notes. */
function document_row_lines(array $row, array $s): array
{
    $note = trim((string) ($row['note'] ?? ''));
    return array_merge(document_row_details($row), $s['show_notes'] && !$s['notes_column'] && $note !== '' ? ['Note: ' . $note] : []);
}

/** Solid tint of $color over $background, so print and Dompdf need no alpha support. */
function document_tint(string $color, string $background, float $alpha): string
{
    $out = '#';
    for ($i = 1; $i < 7; $i += 2) {
        $out .= sprintf('%02x', (int) round(hexdec(substr($color, $i, 2)) * $alpha + hexdec(substr($background, $i, 2)) * (1 - $alpha)));
    }
    return $out;
}

/** Order-page style highlight: note tint wins; a change then shows as a left border on the first cell. */
function document_row_highlight(array $row, array $s, string $background): array
{
    $delta = (int) ($row['quantity_delta'] ?? 0);
    $change = !$s['highlight_changes'] ? '' : ($delta > 0 ? 'increase' : ($delta < 0 || !empty($row['removed']) ? 'decrease' : ''));
    $note = $s['highlight_notes'] && trim((string) ($row['note'] ?? '')) !== '';
    $changeColor = $change === '' ? '' : $s[$change . '_color'];
    return [
        'background' => $note ? document_tint($s['note_color'], $background, .18) : ($change !== '' ? document_tint($changeColor, $background, .15) : $background),
        'border' => $note && $change !== '' ? 'border-left:4px solid ' . $changeColor . ';' : '',
        'class' => ($change !== '' ? ' document-change-' . $change : '') . ($note ? ' document-has-note' : ''),
    ];
}

function document_element_keys(): array
{
    return [
        'heading' => ['business' => 'Business name', 'address' => 'Business address', 'show' => 'Show name', 'title' => 'Document title',
            'contact' => 'Contact', 'dates' => 'Dates', 'reference' => 'Reference', 'total_quantity' => 'Total quantity', 'line_total' => 'Line total', 'logo' => 'Logo'],
        'details' => ['business' => 'Business name', 'show' => 'Show name', 'contact' => 'Contact', 'dates' => 'Dates', 'reference' => 'Reference'],
        'totals' => ['total_quantity' => 'Total quantity', 'line_total' => 'Line total'],
        'text' => ['text' => 'Text'],
        'signature' => ['text' => 'Signature line'],
        'barcode' => ['label' => 'Label', 'image' => 'Barcode image', 'value' => 'Barcode value'],
        'logo' => ['image' => 'Logo'],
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
            $el('total_quantity', 67, 30, 33, 'right'), $el('line_total', 67, 48, 33, 'right'), $el('reference', 0, 75, 66, 'left', 0, false, true),
            $el('logo', 0, 40, 33)]],
        'details' => ['height' => 60, 'elements' => [
            $el('business', 0, 0, 50, 'left', 0, true), $el('show', 50, 0, 50), $el('contact', 0, 35, 50), $el('dates', 50, 35, 50), $el('reference', 0, 70, 100)]],
        'totals' => ['height' => 30, 'elements' => [$el('total_quantity', 0, 0, 50, 'left', 0, true), $el('line_total', 50, 0, 50, 'left', 0, true)]],
        'text' => ['height' => 40, 'elements' => [$el('text', 0, 0, 100)]],
        'signature' => ['height' => 40, 'elements' => [$el('text', 0, 0, 100)]],
        'barcode' => ['height' => 150, 'elements' => [$el('label', 0, 0, 50, 'left', 0, true), $el('image', 0, 15, 50), $el('value', 0, 85, 50)]],
        'logo' => ['height' => 80, 'elements' => [$el('image', 0, 0, 40)]],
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
function document_element_values(array $b, array $data, array $s, int $quantity, float $total, float $font, string $logo = ''): array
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
        'logo' => ['image' => $logo],
        default => [],
    };
    if ($b['type'] === 'heading') {
        $values['logo'] = $s['show_logo'] ? $logo : '';
    }
    if (in_array($b['type'], ['heading', 'totals'], true)) {
        $values['total_quantity'] = (($data['mode'] ?? '') === 'report' ? 'Rows: ' : 'Total quantity: ') . $quantity;
        $values['line_total'] = ($data['mode'] ?? '') !== 'report' && !empty($data['finance']) ? 'Line total: ' . e(money($total)) : '';
    }
    return $values;
}

function document_element_render(array $b, array $data, array $s, int $quantity, float $total, float $font, string $logo = '', bool $editor = false): string
{
    $layout = $b['layout'];
    $values = document_element_values($b, $data, $s, $quantity, $total, $font, $logo);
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
        $html .= '<div class="document-element document-element-' . $el['key'] . '"' . ($editor ? ' data-element-key="' . e($el['key']) . '"' : '') . ' style="position:absolute;left:' . $el['x'] . '%;top:' . $top . 'px;width:' . $el['w']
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
                + ['required_quantity' => 0, 'spare_quantity' => 0]
                + ($code !== '' ? ['category_code' => $code] : [])
                + ($finance ? ['unit_cost' => $cost] : []);
        }
        $grouped[$key]['quantity'] += $quantity;
        foreach (['required_quantity', 'spare_quantity'] as $field) {
            $grouped[$key][$field] = $grouped[$key][$field] !== null && isset($r[$field]) ? $grouped[$key][$field] + max(0, (int) $r[$field]) : null;
        }
        if (isset($r['quantity_delta'])) {
            $grouped[$key]['quantity_delta'] = ($grouped[$key]['quantity_delta'] ?? 0) + (int) $r['quantity_delta'];
            $grouped[$key]['quantity_label'] = projects_order_quantity_label($grouped[$key]['quantity'], $grouped[$key]['quantity_delta']);
            if (isset($r['required_quantity'], $r['spare_quantity'])) {
                $breakdown = 'Required: ' . (int) $r['required_quantity'] . '; Spare: ' . (int) $r['spare_quantity'];
                $previous = $grouped[$key]['quantity_breakdown'] ?? '';
                $grouped[$key]['quantity_breakdown'] = $previous === '' || $previous === $breakdown ? $breakdown : $previous . ' | ' . $breakdown;
            }
        }
        $note = trim((string) ($r['notes'] ?? ''));
        if ($note !== '' && !in_array($note, explode("\n", $grouped[$key]['note'] ?? ''), true)) {
            $grouped[$key]['note'] = isset($grouped[$key]['note']) ? $grouped[$key]['note'] . "\n" . $note : $note;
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
    if ($kind === 'report') {
        return false;
    }
    if (!can('reports.view') || !isset(document_visible_kinds()[$kind])) {
        return false;
    }
    if (document_operation_kind($kind)) {
        return can('operations.view') || can('operations.manage');
    }
    return can('projects.view')
        && can(in_array($kind, ['invoice', 'rental-receipt'], true) ? 'projects.finance' : 'projects.assets');
}

/** Older snapshots can know a total without recording a required/spare split. */
function document_recorded_quantity(array $line): ?int
{
    return isset($line['required_quantity'], $line['spare_quantity'])
        ? max(0, (int) $line['required_quantity']) + max(0, (int) $line['spare_quantity'])
        : (isset($line['quantity']) ? max(0, (int) $line['quantity']) : null);
}

function document_quantity_changes(array $lines, ?array $comparison): array
{
    $changes = array_column(projects_order_quantity_changes($lines, $comparison), null, 'asset_type_id');
    $current = array_column($lines, null, 'asset_type_id');
    $previous = array_column($comparison['lines'] ?? [], null, 'asset_type_id');
    foreach ($current as $id => $line) {
        if (isset($line['required_quantity'], $line['spare_quantity'])
            && (!isset($previous[$id]) || isset($previous[$id]['required_quantity'], $previous[$id]['spare_quantity']))) {
            continue;
        }
        $row = $changes[$id];
        $row['required_quantity'] = $line['required_quantity'] ?? null;
        $row['spare_quantity'] = $line['spare_quantity'] ?? null;
        $quantity = document_recorded_quantity($line);
        $row['quantity'] = $quantity ?? 0;
        unset($row['quantity_delta'], $row['required_delta'], $row['spare_delta'], $row['removed']);
        $before = isset($previous[$id]) ? document_recorded_quantity($previous[$id]) : 0;
        if ($comparison !== null && $quantity !== null && $before !== null) {
            $row['quantity_delta'] = $quantity - $before;
            if ($quantity === 0 && $row['quantity_delta'] < 0) {
                $row['removed'] = true;
            }
        }
        $changes[$id] = $row;
    }
    foreach ($previous as $id => $line) {
        if (isset($current[$id]) || isset($line['required_quantity'], $line['spare_quantity'])) {
            continue;
        }
        $row = array_intersect_key($line, array_flip(['asset_type_id', 'name', 'category_name', 'category_id', 'category_code']));
        $row += ['quantity' => 0, 'required_quantity' => null, 'spare_quantity' => null, 'removed' => true];
        $quantity = document_recorded_quantity($line);
        if ($quantity !== null) {
            $row['quantity_delta'] = -$quantity;
        }
        $changes[$id] = $row;
    }
    return array_values($changes);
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
            $quantityChanges = document_quantity_changes($lines, $comparison);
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
            $change = $quantityChanges[$line['asset_type_id']] ?? [];
            if (!isset($line['required_quantity'], $line['spare_quantity'])) {
                $change['required_quantity'] = $line['required_quantity'] ?? null;
                $change['spare_quantity'] = $line['spare_quantity'] ?? null;
                $change['quantity'] = (int) ($line['quantity'] ?? 0);
            }
            $rows[] = $type + $change + ['quantity' => isset($line['required_quantity'], $line['spare_quantity']) ? (int) $line['required_quantity'] + (int) $line['spare_quantity'] : (int) ($line['quantity'] ?? 0), 'unit_cost' => $line['rental_price'] ?? 0,
                'required_quantity' => $line['required_quantity'] ?? null, 'spare_quantity' => $line['spare_quantity'] ?? null,
                'components' => $line['components'] ?? [], 'linked_accessories' => $line['linked_accessories'] ?? [], 'notes' => is_string($line['notes'] ?? null) ? $line['notes'] : ''];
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
        $rows = DB::all('SELECT t.id AS asset_type_id,t.name,t.category_id,l.required_quantity,l.spare_quantity,(l.required_quantity+l.spare_quantity) AS quantity,l.rental_price AS unit_cost,l.notes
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
function document_item_fragments(array $row, array $s, array $block, ?array $effectiveWidths = null): array
{
    $reference = $s['layout'] === 'reference';
    $widths = $effectiveWidths ?? ($reference ? $s['reference_widths'] : $s['column_widths']);
    if ($effectiveWidths === null && $s['notes_column']) {
        $widths[] = 20;
    }
    $font = ($block['sizing']['text_size'] ?? 0) ?: $s['size'];
    $width = ($block['sizing']['width'] ?? 100) / 100;
    $capacity = static function (int $column) use ($font, $width, $widths, $s): array {
        $pixels = $font * 4 / 3 * .9;
        $characters = max(1, (int) floor((680 * $width * $widths[$column] / 100 - 2 * $s['cell_padding']) / ($pixels * .8)));
        $lines = max(1, (int) floor(100 / ($pixels * ($s['layout'] === 'legacy' ? 1.45 : 1.2))));
        return [$characters, $lines];
    };
    $split = static function (string $text, int $column) use ($capacity): array {
        [$characters, $lines] = $capacity($column);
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
    $details = implode("\n", document_row_lines($row, $s));
    $names = $split($reference ? (string) $row['name'] : $row['name'] . ($details !== '' ? "\n" . $details : ''), $reference ? 1 : 0);
    $descriptions = $reference ? $split($details, 2) : [''];
    $notes = [''];
    if ($s['notes_column'] && $s['show_notes']) {
        $note = trim((string) ($row['note'] ?? ''));
        [$characters, $lines] = $capacity(count($widths) - 1);
        $notes = [];
        $part = '';
        $partLength = 0;
        $line = 1;
        $column = 0;
        foreach (mb_str_split($note) as $character) {
            if ($partLength >= 600 || ($character !== "\n" && $column >= $characters && $line >= $lines)) {
                $notes[] = $part;
                $part = '';
                $partLength = 0;
                $line = 1;
                $column = 0;
            } elseif ($character !== "\n" && $column >= $characters) {
                $line++;
                $column = 0;
            }
            $part .= $character;
            $partLength++;
            if ($character === "\n") {
                if ($line >= $lines) {
                    $notes[] = $part;
                    $part = '';
                    $partLength = 0;
                    $line = 1;
                } else {
                    $line++;
                }
                $column = 0;
            } else {
                $column++;
            }
        }
        if ($part !== '' || !$notes) {
            $notes[] = $part;
        }
    }
    [$nameCapacity] = $capacity($reference ? 1 : 0);
    $context = preg_replace('/\s+/u', ' ', trim((string) $row['name'])) ?? (string) $row['name'];
    if (mb_strlen($context) > $nameCapacity) {
        $context = mb_substr($context, 0, max(1, $nameCapacity - 1)) . '…';
    }
    $out = [];
    for ($i = 0; $i < max(count($names), count($descriptions), count($notes)); $i++) {
        $name = $names[$i] ?? '';
        $description = $descriptions[$i] ?? '';
        $note = $notes[$i] ?? '';
        $out[] = ['name' => $name, 'description' => $description, 'note' => $note,
            'context' => $i > 0 && $name === '' && $description === '' && $note !== '' ? $context : '',
            'continuation' => $i > 0];
    }
    return $out;
}

/** Per-column alignment classes, shared by header and data cells so they always line up. */
function document_item_column_classes(bool $reference): array
{
    return $reference ? ['document-center', 'document-text-col', 'document-text-col', 'document-num', 'document-num']
        : ['document-text-col', 'document-num', 'document-num', 'document-num'];
}

function document_equipment_column_ids(): array
{
    return ['line', 'item', 'description', 'quantity', 'unit_cost', 'line_total', 'required', 'spare', 'notes'];
}

/** Reorder metadata, never query expressions. Unknown saved report keys are ignored. */
function document_order_columns(array $columns, array $order): array
{
    $sorted = [];
    foreach ($order as $key) {
        if (array_key_exists($key, $columns)) {
            $sorted[$key] = $columns[$key];
        }
    }
    return $sorted + $columns;
}

/** Stable IDs bind heading, value, width and alignment together. */
function document_equipment_columns(array $s, bool $finance): array
{
    $reference = $s['layout'] === 'reference';
    $ids = $reference ? ['line', 'item', 'description', 'quantity', 'unit_cost'] : ['item', 'quantity', 'unit_cost', 'line_total'];
    $labels = $reference ? $s['reference_labels'] : $s['column_labels'];
    $widths = $reference ? $s['reference_widths'] : $s['column_widths'];
    $classes = document_item_column_classes($reference);
    $columns = [];
    foreach ($ids as $i => $id) {
        if ((!$finance && in_array($id, ['unit_cost', 'line_total'], true)) || ($id === 'quantity' && !$s['show_quantity'])) {
            continue;
        }
        $columns[$id] = ['label' => $labels[$i], 'width' => $widths[$i], 'class' => $classes[$i], 'index' => $i];
    }
    // Keep the historical notes placement until the user explicitly reorders.
    if ($s['notes_column'] && isset($columns['quantity'])) {
        $quantity = $columns['quantity'];
        unset($columns['quantity']);
        $columns['quantity'] = $quantity;
    }
    $extra = (int) $s['notes_column'] * 20 + (int) $s['show_required'] * 12 + (int) $s['show_spare'] * 12;
    $base = array_sum(array_column($columns, 'width'));
    foreach ($columns as &$column) {
        $column['width'] = $column['width'] / $base * (100 - $extra);
    }
    unset($column);
    foreach (['required' => ['show_required', 'Used / Required', 12], 'spare' => ['show_spare', 'Spare', 12], 'notes' => ['notes_column', 'Notes', 20]] as $id => [$flag, $label, $width]) {
        if ($s[$flag]) {
            $columns[$id] = ['label' => $label, 'width' => $width, 'class' => $id === 'notes' ? 'document-text-col' : 'document-num'];
        }
    }
    return document_order_columns($columns, $s['equipment_column_order']);
}

/** Business logo as a data URI (PDF only allows data://). Empty when missing, oversized or not an allowed raster image. */
function document_logo_uri(?string $path = null): string
{
    if ($path === null) {
        if (!defined('APP_INSTALLED') || !function_exists('brand_logo_path')) {
            return '';
        }
        try {
            $path = brand_logo_path('logo');
        } catch (Throwable) {
            return '';
        }
    }
    if (!is_string($path) || $path === '' || !is_file($path) || !is_readable($path)) {
        return '';
    }
    $size = filesize($path);
    if (!preg_match('/\.(png|jpe?g|webp|gif)$/iD', $path) || $size === false || $size < 1 || $size > 2 * 1024 * 1024) {
        return '';
    }
    $info = @getimagesize($path);
    $mime = is_array($info) ? ($info['mime'] ?? '') : '';
    if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
        return '';
    }
    $bytes = file_get_contents($path);
    return $bytes === false ? '' : 'data:' . $mime . ';base64,' . base64_encode($bytes);
}

/** Logo image (or, in the editor only, a placeholder linking to settings). */
function document_logo_html(array $s, array $data, array $options): string
{
    $uri = array_key_exists('logo_uri', $options) ? (string) $options['logo_uri'] : document_logo_uri();
    if ($uri !== '' && !preg_match('#^data:image/(png|jpeg|webp|gif);base64,[A-Za-z0-9+/=]+$#D', $uri)) {
        $uri = '';
    }
    if ($uri !== '') {
        return '<img class="document-logo" src="' . e($uri) . '" alt="' . e(($data['business'] ?? '') !== '' ? $data['business'] . ' logo' : 'Logo')
            . '" style="height:' . $s['logo_height'] . 'px;width:auto;max-width:100%">';
    }
    if (empty($options['editor'])) {
        return '';
    }
    return '<span class="document-logo-placeholder" style="display:inline-block;box-sizing:border-box;height:' . $s['logo_height'] . 'px;line-height:' . max(12, $s['logo_height'] - 2)
        . 'px;padding:0 10px;border:1px dashed #9aa8b8;color:#667382;font-size:8pt">No logo uploaded · <a href="' . e(url('admin/settings')) . '" target="_blank" rel="noopener">Admin › Settings</a></span>';
}

function document_logo_row(array $s, string $logo, string $extra = ''): string
{
    return $logo === '' ? '' : '<div class="document-logo-row" style="text-align:' . $s['logo_position'] . ';margin:0 0 8px;' . $extra . '">' . $logo . '</div>';
}

/** Modern header presets: tables and inline styles only, so print and Dompdf render identically. */
function document_header_html(array $s, array $data, string $title, int $quantity, float $total, string $logo): string
{
    $reset = 'border:0;padding:0;vertical-align:top;white-space:normal;';
    $business = '<strong>' . e($data['business'] ?? '') . '</strong>' . (empty($data['business_address']) ? '' : '<br>' . nl2br(e($data['business_address'])));
    $show = '<strong>' . e($data['show'] ?? '') . '</strong>';
    $totals = ($data['mode'] ?? '') === 'report' ? 'Rows: ' . $quantity
        : 'Total quantity: ' . $quantity . (!empty($data['finance']) ? '<br>Line total: ' . e(money($total)) : '');
    $box = $s['header_box'] ? 'background:' . $s['header_background'] . ';border:1px solid ' . $s['accent'] . ';padding:10px;' : '';
    $h1 = 'margin:0 0 2px;color:inherit;line-height:1.2;';
    switch ($s['header_style']) {
        case 'band':
            $band = $reset . 'background:' . $s['accent'] . ';color:#ffffff;padding:12px 14px;';
            return '<table class="document-header document-header-band" style="table-layout:fixed;width:100%;border-collapse:collapse;font-size:1em;color:' . $s['header_color'] . '">'
                . ($logo !== '' ? '<tr><td colspan="2" style="' . $band . 'padding-bottom:0;text-align:' . $s['logo_position'] . '">' . $logo . '</td></tr>' : '')
                . '<tr><td style="' . $band . 'width:55%">' . $business . '</td><td style="' . $band . 'width:45%;text-align:right"><h1 style="' . $h1 . 'color:#ffffff">' . $title . '</h1></td></tr>'
                . '<tr><td style="' . $reset . 'padding:8px 14px">' . $show . '</td><td style="' . $reset . 'padding:8px 14px;text-align:right">' . $totals . '</td></tr></table>';
        case 'split':
            return '<div class="document-header document-header-split" style="color:' . $s['header_color'] . ';' . $box . '">' . document_logo_row($s, $logo)
                . '<table style="table-layout:fixed;width:100%;border-collapse:collapse;font-size:1em"><tr><td style="' . $reset . 'width:50%;padding-right:14px">' . $business . '</td>'
                . '<td style="' . $reset . 'width:50%;padding-left:14px;border-left:1px solid ' . $s['accent'] . '"><h1 style="' . $h1 . '">' . $title . '</h1>' . $show . '<br>' . $totals . '</td></tr></table></div>';
        case 'centered':
            return '<div class="document-header document-header-centered" style="text-align:center;color:' . $s['header_color'] . ';padding-bottom:8px;border-bottom:1px solid ' . $s['accent'] . ';' . $box . '">'
                . document_logo_row($s, $logo) . $business . '<h1 style="' . $h1 . 'margin:6px 0 2px">' . $title . '</h1><div>' . $show . '</div><div style="font-size:.9em">' . $totals . '</div></div>';
        default:
            return '<div class="document-header document-header-minimal" style="color:' . $s['header_color'] . ';' . $box . '">' . document_logo_row($s, $logo)
                . '<table style="table-layout:fixed;width:100%;border-collapse:collapse;font-size:1em"><tr><td style="' . $reset . 'width:60%;padding-bottom:6px;border-bottom:1px solid ' . $s['accent'] . '"><h1 style="' . $h1 . '">' . $title . '</h1>' . $show . '</td>'
                . '<td style="' . $reset . 'width:40%;padding-bottom:6px;text-align:right;border-bottom:1px solid ' . $s['accent'] . '">' . $business . '<div style="margin-top:4px;font-size:.9em">' . $totals . '</div></td></tr></table></div>';
    }
}

/**
 * $options: editor (bool) adds data-block-index / data-element-key hooks and a logo placeholder for the
 * visual editor only; logo_uri overrides the uploaded business logo (tests).
 */
function document_render(array $definition, array $data, array $options = []): string
{
    $definition = document_definition($definition);
    if (($data['mode'] ?? '') === 'report') {
        return document_report_render($definition, $data, $options);
    }
    $editor = !empty($options['editor']);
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
    $needsLogo = $s['show_logo'] || in_array('logo', array_column($definition['blocks'], 'type'), true);
    $logo = $needsLogo ? document_logo_html($s, $data, $options) : '';
    foreach ($definition['blocks'] as $index => $b) {
        $text = e(document_text($b['text'], $data));
        $html .= '<div class="document-content-block document-block-' . $b['type'] . '"' . ($editor ? ' data-block-index="' . $index . '" data-block-type="' . $b['type'] . '"' : '')
            . ' style="' . document_block_style($b, $s) . '">';
        $font = $b['sizing']['text_size'] ?? 0;
        $font = $font ?: $s['size'];
        if (isset($b['layout'])) {
            $positionedLogo = in_array('logo', array_column($b['layout']['elements'], 'key'), true);
            if ($b['type'] === 'heading' && $s['show_logo'] && !$positionedLogo) {
                $html .= document_logo_row($s, $logo);
            }
            $html .= document_element_render($b, $data, $s, $quantity, (float) $total, $font, $logo, $editor) . '</div>';
            continue;
        }
        switch ($b['type']) {
            case 'heading':
                $headerLogo = $s['show_logo'] ? $logo : '';
                if ($s['header_style'] !== 'classic') {
                    $html .= document_header_html($s, $data, $text, $quantity, (float) $total, $headerLogo);
                    break;
                }
                $html .= document_logo_row($s, $headerLogo);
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
            case 'logo': $html .= document_logo_row($s, $logo, 'margin:0;'); break;
            case 'spacer': $html .= '<div class="document-spacer" style="height:' . (isset($b['sizing']) ? 0 : 24) . 'px"></div>'; break;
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
                $columns = document_equipment_columns($s, $data['finance']);
                $count = count($columns);
                $html .= '<h2>' . $text . '</h2><table' . ($editor ? ' data-column-kind="equipment" data-columns="' . e(json_encode(array_map(fn ($column) => $column['label'], $columns), JSON_THROW_ON_ERROR)) . '"' : '') . ' style="table-layout:fixed;border-collapse:' . ($s['cell_spacing'] ? 'separate' : 'collapse') . ';border-spacing:' . $s['cell_spacing'] . 'px"><colgroup>';
                $baseWidths = $reference ? $s['reference_widths'] : $s['column_widths'];
                $fragmentWidths = $baseWidths;
                foreach ($columns as $column) {
                    if (isset($column['index'])) {
                        $fragmentWidths[$column['index']] = $column['width'];
                    }
                }
                if ($s['notes_column']) {
                    $fragmentWidths[] = 20;
                }
                $quantityPadding = 'padding-left:' . max(12, $s['cell_padding']) . 'px;padding-right:' . max(12, $s['cell_padding']) . 'px;';
                foreach ($columns as $column) {
                    $html .= '<col style="width:' . round($column['width'], 4) . '%">';
                }
                $header = '<tr class="document-column-header">';
                foreach ($columns as $id => $column) {
                    $header .= '<th' . ($editor ? ' data-column-id="' . $id . '"' : '') . ' class="' . $column['class'] . '" style="width:' . round($column['width'], 4) . '%;' . document_cell_style($s, 'table_header', $font * .9) . ($id === 'quantity' ? $quantityPadding : '') . 'background:' . $s['table_header_background'] . ';color:' . $s['table_header_color'] . '">' . e($column['label']) . '</th>';
                }
                $header .= '</tr>';
                $headerMode = $s['table_header_mode'] === 'auto' ? ($reference ? 'repeat' : 'top') : $s['table_header_mode'];
                if ($headerMode === 'repeat' && !$s['show_categories']) {
                    $headerMode = 'top';
                }
                $html .= '</colgroup>' . ($headerMode === 'top' ? '<thead>' . $header . '</thead>' : '') . '<tbody>';
                $category = null;
                $rowIndex = 0;
                foreach ($data['rows'] as $r) {
                    if ($category !== $r['category']) {
                        $category = $r['category'];
                        $html .= ($s['show_categories'] ? '<tr class="document-category"><th colspan="' . $count . '" style="' . document_cell_style($s, 'category', $font * .9) . 'background:' . $s['category_background'] . ';color:' . $s['category_color'] . '">' . e($category) . '</th></tr>' : '')
                            . ($headerMode === 'repeat' ? $header : '');
                    }
                    $background = $s['alternate_rows'] && $rowIndex % 2 ? $s['alternate_background'] : $s['row_background'];
                    $highlight = document_row_highlight($r, $s, $background);
                    $rowIndex++;
                    $restricted = !$data['finance'] || ($r['unit_cost'] ?? null) === null;
                    $fragments = document_item_fragments($r, $s, $b, $fragmentWidths);
                    foreach ($fragments as $fragment) {
                    $continuation = $fragment['continuation'];
                    $html .= '<tr class="document-item' . ($continuation ? ' document-continuation' : '') . $highlight['class'] . '">';
                    $quantityText = e($s['show_deltas'] ? ($r['quantity_label'] ?? (string) $r['quantity']) : (string) $r['quantity']);
                    $unitText = !empty($r['removed']) ? '—' : ($restricted ? 'Restricted' : e(money($r['unit_cost'])));
                    $lineText = !empty($r['removed']) ? '—' : ($restricted ? 'Restricted' : e(money($r['unit_cost'] * $r['quantity'])));
                    $values = $reference ? [$continuation ? '' : (string) $rowIndex, nl2br(e($fragment['name'])), nl2br(e($fragment['description'])), $continuation ? '' : $quantityText, $continuation ? '' : $unitText]
                        : [nl2br(e($fragment['name'])), $continuation ? '' : $quantityText, $continuation ? '' : $unitText, $continuation ? '' : $lineText];
                    if (!$reference && count($fragments) === 1) {
                        $lines = document_row_lines($r, $s);
                        $values[0] = e($r['name']) . (!$lines ? '' : '<br><small>' . implode('<br>', array_map('e', $lines)) . '</small>');
                    }
                    if ($fragment['context'] !== '') {
                        $values[$reference ? 1 : 0] = '<small class="document-item-context">' . e($fragment['context']) . '</small>';
                    }
                    $boundValues = [];
                    foreach ($columns as $id => $column) {
                        $boundValues[$id] = isset($column['index']) ? $values[$column['index']]
                            : ($id === 'notes' ? nl2br(e($fragment['note']))
                                : ($continuation ? '' : (isset($r[$id === 'required' ? 'required_quantity' : 'spare_quantity']) ? (string) (int) $r[$id === 'required' ? 'required_quantity' : 'spare_quantity'] : '—')));
                    }
                    $first = true;
                    foreach ($boundValues as $id => $value) {
                        $html .= '<td class="' . $columns[$id]['class'] . '" style="' . $cell . ($id === 'quantity' ? $quantityPadding : '') . 'background:' . $highlight['background'] . ($first && $highlight['border'] !== '' ? ';' . $highlight['border'] : '') . '">' . $value . '</td>';
                        $first = false;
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
function document_report_render(array $definition, array $data, array $options = []): string
{
    $s = $definition['styles'];
    $columns = array_filter($data['columns'], fn ($c) => ($c['type'] ?? 'text') !== 'money'
        || (values_enabled() && (!empty($data['report_money_authorized']) || can('projects.finance'))));
    $baseWidths = $s['layout'] === 'reference' ? $s['reference_widths'] : $s['column_widths'];
    $widths = count($data['columns']) <= count($baseWidths) ? array_slice($baseWidths, 0, count($data['columns'])) : array_fill(0, count($data['columns']), 1);
    $widths = $data['columns'] ? array_combine(array_keys($data['columns']), $widths) : [];
    $columns = document_order_columns($columns, $s['report_column_order']);
    $widths = array_map(fn ($key) => $widths[$key], array_keys($columns));
    $tokens = $data + ['contact' => '', 'client' => '', 'contact_label' => '', 'dates' => '', 'reference' => '', 'business_address' => '', 'finance' => false];
    $editor = !empty($options['editor']);
    $quantity = count($data['rows']);
    $needsLogo = $s['show_logo'] || in_array('logo', array_column($definition['blocks'], 'type'), true);
    $logo = $needsLogo ? document_logo_html($s, $tokens, $options) : '';
    $html = '<article class="document-paper document-' . $s['layout'] . '" style="font-family:' . $s['font'] . ';font-size:' . $s['size'] . 'pt;--doc-accent:' . $s['accent'] . ';text-align:' . $s['align'] . '">';
    foreach ($definition['blocks'] as $index => $block) {
        if ($block['type'] === 'barcode') {
            if ($editor) {
                $html .= '<div class="document-content-block document-block-barcode" data-block-index="' . $index . '" data-block-type="barcode">Barcode is not used in reports.</div>';
            }
            continue;
        }
        $text = e(document_text($block['text'], $tokens));
        $html .= '<div class="document-content-block document-block-' . $block['type'] . '"' . ($editor ? ' data-block-index="' . $index . '" data-block-type="' . $block['type'] . '"' : '') . ' style="' . document_block_style($block, $s) . '">';
        $font = ($block['sizing']['text_size'] ?? 0) ?: $s['size'];
        if (isset($block['layout'])) {
            if ($block['type'] === 'heading' && $s['show_logo'] && !in_array('logo', array_column($block['layout']['elements'], 'key'), true)) {
                $html .= document_logo_row($s, $logo);
            }
            $html .= document_element_render($block, $tokens, $s, $quantity, 0, $font, $logo, $editor) . '</div>';
            continue;
        }
        switch ($block['type']) {
            case 'heading':
                if ($s['header_style'] !== 'classic') {
                    $html .= document_header_html($s, $tokens, $text, $quantity, 0, $s['show_logo'] ? $logo : '');
                } else {
                    $html .= document_logo_row($s, $s['show_logo'] ? $logo : '')
                        . '<h1 style="color:' . $s['header_color'] . ';' . ($s['header_box'] ? 'background:' . $s['header_background'] . ';border:1px solid ' . $s['accent'] . ';padding:16px;' : '')
                        . document_cell_style($s, 'heading', $font * 2) . '">' . $text . '</h1>';
                }
                break;
            case 'details':
                $html .= '<p>' . e($tokens['business']) . ' · ' . e($tokens['show']) . '<br>' . e($tokens['reference']) . '</p>';
                break;
            case 'items':
                $html .= '<h2>' . $text . '</h2><table' . ($editor ? ' data-column-kind="report" data-columns="' . e(json_encode(array_map(fn ($column) => $column['label'], $columns), JSON_THROW_ON_ERROR)) . '"' : '') . ' style="table-layout:fixed;border-collapse:' . ($s['cell_spacing'] ? 'separate' : 'collapse') . ';border-spacing:' . $s['cell_spacing'] . 'px"><colgroup>';
                $percent = $widths ? array_map(fn ($width) => round($width / array_sum($widths) * 100, 4), $widths) : [];
                foreach ($percent as $width) {
                    $html .= '<col style="width:' . $width . '%">';
                }
                $html .= '</colgroup><thead' . ($s['table_header_mode'] === 'hidden' ? ' style="display:none"' : '') . '><tr class="document-column-header">';
                $i = 0;
                foreach ($columns as $key => $column) {
                    $html .= '<th' . ($editor && preg_match('/^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/D', (string) $key) ? ' data-column-id="' . e($key) . '"' : '') . ' class="' . (in_array($column['type'] ?? 'text', ['money', 'number', 'percent'], true) ? 'document-num' : 'document-text-col') . '" style="width:' . $percent[$i++] . '%;' . document_cell_style($s, 'table_header', $font) . 'background:' . $s['table_header_background'] . ';color:' . $s['table_header_color'] . '">' . e($column['label']) . '</th>';
                }
                $html .= '</tr></thead><tbody>';
                foreach ($data['rows'] as $i => $row) {
                    $html .= '<tr>';
                    foreach ($columns as $key => $column) {
                        $html .= '<td class="' . (in_array($column['type'] ?? 'text', ['money', 'number', 'percent'], true) ? 'document-num' : 'document-text-col') . '" style="' . document_cell_style($s, 'item', $font) . 'background:' . ($s['alternate_rows'] && $i % 2 ? $s['alternate_background'] : $s['row_background']) . '">' . document_report_cell($column, $row[$key] ?? null) . '</td>';
                    }
                    $html .= '</tr>';
                }
                if (!$data['rows']) {
                    $html .= '<tr><td colspan="' . max(1, count($columns)) . '">No matching records.</td></tr>';
                }
                $html .= '</tbody>';
                if (!empty($data['totals']) && is_array($data['totals'])) {
                    $html .= '<tfoot><tr>';
                    $first = true;
                    foreach ($columns as $key => $column) {
                        $value = $data['totals'][$key] ?? null;
                        $html .= '<td style="' . document_cell_style($s, 'item', $font) . 'font-weight:bold">' . ($value === null ? ($first ? 'Total' : '') : document_report_cell($column, $value)) . '</td>';
                        $first = false;
                    }
                    $html .= '</tr></tfoot>';
                }
                $html .= '</table>';
                break;
            case 'totals': $html .= '<p><strong>Rows: ' . count($data['rows']) . '</strong></p>'; break;
            case 'signature': $html .= '<p>' . $text . ' __________________________________</p>'; break;
            case 'text': $html .= '<p>' . nl2br($text) . '</p>'; break;
            case 'logo': $html .= document_logo_row($s, $logo, 'margin:0;'); break;
            case 'spacer': $html .= '<div class="document-spacer" style="height:' . (isset($block['sizing']) ? 0 : 24) . 'px"></div>'; break;
        }
        $html .= '</div>';
    }
    if (!empty($data['filters'])) {
        $html .= '<p class="document-report-filters"><strong>Filters:</strong> ' . nl2br(e($data['filters'])) . '</p>';
    }
    if (!empty($data['summary'])) {
        $html .= '<div class="document-report-summary"><strong>Summary</strong><ul>';
        foreach ($data['summary'] as $item) {
            $html .= '<li>' . e((string) ($item['label'] ?? $item[0] ?? '')) . ': ' . e((string) ($item['value'] ?? $item[1] ?? '')) . '</li>';
        }
        $html .= '</ul></div>';
    }
    return $html . (empty($data['note']) ? '' : '<p class="document-report-note">' . nl2br(e($data['note'])) . '</p>') . '</article>';
}

/** Format report values as printable text, including badge/link labels. */
function document_report_cell(array $column, mixed $value): string
{
    if (is_array($value)) {
        $value = $value['label'] ?? $value['text'] ?? $value['value'] ?? '';
    }
    if ($value === null || $value === '') {
        return '—';
    }
    if (!is_scalar($value)) {
        return '';
    }
    $type = $column['type'] ?? 'text';
    $formatted = match ($type) {
        'money' => money($value),
        'number' => number_format((float) $value, (int) ($column['decimals'] ?? (is_numeric($value) && floor((float) $value) != (float) $value ? 1 : 0))),
        'percent' => number_format((float) $value, 1) . '%',
        'date' => fmt_date((string) $value),
        'datetime' => fmt_date((string) $value, true),
        default => (string) $value,
    };
    return nl2br(e($formatted));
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
    // A Notes column is appended only when at least one row carries an order-line note.
    $notes = (bool) array_filter($data['rows'], fn ($r) => trim((string) ($r['note'] ?? '')) !== '');
    fputcsv($out, array_merge(['Category', 'Equipment', 'Total quantity'], $finance ? ['Unit cost', 'Line total'] : [], $notes ? ['Notes'] : []));
    foreach ($data['rows'] as $r) {
        $lines = document_row_details($r, true);
        $name = $r['name'] . (!$lines ? '' : ' · ' . implode('; ', $lines));
        fputcsv($out, array_merge([$safe($r['category']), $safe($name), $r['quantity_label'] ?? $r['quantity']],
            $finance ? [$r['unit_cost'] ?? '', ($r['unit_cost'] ?? null) === null ? '' : round($r['quantity'] * $r['unit_cost'], 2)] : [],
            $notes ? [$safe(str_replace("\n", '; ', trim((string) ($r['note'] ?? ''))))] : []));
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

/** Built-in editor sample; includes an increase, a decrease, a removed line and notes so highlights are visible. */
function document_sample_data(): array
{
    $finance = values_enabled() && can('projects.finance');
    $data = ['show' => 'Example show', 'contact' => 'Alex Example', 'client' => 'Alex Example', 'contact_label' => ProductionContact::label(),
        'business' => setting('business.name', 'RMS'), 'business_address' => setting('business.address', ''), 'dates' => 'Show start – show end',
        'reference' => 'Preview · sample data', 'barcode' => 'SHOW-EXAMPLE', 'finance' => $finance, 'currency' => setting('business.currency_symbol', '£'),
        'rows' => [
            ['category' => 'Lighting', 'name' => 'Example wash light', 'category_code' => 'LX - FIX - LED', 'quantity' => 6, 'unit_cost' => 25,
                'required_quantity' => 5, 'spare_quantity' => 1,
                'details' => ['Includes 2 × Power cable'], 'quantity_delta' => 2, 'quantity_label' => '6 (+2)'],
            ['category' => 'Lighting', 'name' => 'Example spot light', 'category_code' => 'LX - SPOT', 'quantity' => 3, 'unit_cost' => 30,
                'required_quantity' => 3, 'spare_quantity' => 0,
                'quantity_delta' => 0, 'quantity_label' => '3', 'note' => 'Rig on the upstage truss.'],
            ['category' => 'Lighting', 'name' => 'Example hazer', 'category_code' => 'LX - FX', 'quantity' => 0, 'unit_cost' => null,
                'required_quantity' => 0, 'spare_quantity' => 0,
                'details' => ['Removed from order'], 'quantity_delta' => -1, 'quantity_label' => '0 (-1)', 'removed' => true],
            ['category' => 'Sound', 'name' => 'Example speaker', 'category_code' => 'SND - SPK', 'quantity' => 2, 'unit_cost' => 40,
                'required_quantity' => 2, 'spare_quantity' => 0,
                'quantity_delta' => -1, 'quantity_label' => '2 (-1)', 'note' => 'Bring spare driver.'],
        ]];
    if (!$finance) {
        unset($data['currency']);
        foreach ($data['rows'] as &$row) {
            unset($row['unit_cost']);
        }
        unset($row);
    }
    return $data;
}

function document_report_sample_data(): array
{
    return ['mode' => 'report', 'show' => 'Projects by status', 'business' => setting('business.name', 'RMS'),
        'business_address' => setting('business.address', ''), 'reference' => 'Preview · sample data',
        'columns' => ['project' => ['label' => 'Project', 'type' => 'link'], 'status' => ['label' => 'Status', 'type' => 'badge'],
            'count' => ['label' => 'Items', 'type' => 'number'], 'usage' => ['label' => 'Utilisation', 'type' => 'percent']],
        'rows' => [['project' => ['label' => 'Summer festival', 'url' => '/projects/shows/1'], 'status' => ['label' => 'Confirmed', 'color' => '#2fb344'], 'count' => 12, 'usage' => 75],
            ['project' => 'Autumn event', 'status' => 'Planning', 'count' => 8, 'usage' => 42.5]],
        'totals' => ['count' => 20], 'summary' => [['label' => 'Projects', 'value' => '2']],
        'filters' => 'Status: All', 'note' => 'Example report data.'];
}

/** Recent shows offered as editor sample data (empty without show access). */
function document_preview_shows(int $limit = 200): array
{
    if (!can('projects.view') || !can('projects.assets')) {
        return [];
    }
    return DB::all('SELECT id,name,start_at FROM projects WHERE deleted_at IS NULL ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
}

/**
 * Server-rendered editor preview (identical markup to print/PDF plus editor hooks).
 * Throws InvalidArgumentException (422) for bad input; HttpException for permission failures.
 */
function document_preview_payload(mixed $raw, mixed $kind, int $showId, mixed $reportSource = '', mixed $reportFilters = '{}'): array
{
    if (!can('reports.view') || !can('reports.templates')) {
        abort(403);
    }
    if (!is_string($raw) || $raw === '' || strlen($raw) > 150000) {
        throw new InvalidArgumentException('Template is too large or missing.');
    }
    if (!is_string($kind) || !isset(document_visible_kinds()[$kind])) {
        throw new InvalidArgumentException('Choose a supported document type.');
    }
    $definition = document_definition(json_decode($raw, true));
    $data = $kind === 'report' ? document_report_sample_data() : document_sample_data();
    $source = 'example';
    $notice = '';
    if ($kind === 'report' && $reportSource !== '') {
        require_once __DIR__ . '/_document_sources.php';
        $data = document_report_preview_data($reportSource, $reportFilters);
        $source = $reportSource;
        $notice = 'Actual report columns · up to 100 rows. Saved ordering also applies when printing this report.';
    }
    if ($showId > 0 && $kind !== 'report') {
        if (!can('projects.view') || !can('projects.assets')) {
            abort(403);
        }
        try {
            $data = document_data($showId, $kind);
            $source = 'show';
        } catch (HttpException $ex) {
            $reason = match ($ex->status) {
                403 => 'You do not have access to this document type for shows.',
                404 => 'That show was not found.',
                default => $ex->getMessage() !== '' ? $ex->getMessage() : 'Show data is unavailable.',
            };
            $notice = $reason . ' Showing example data instead.';
        }
    }
    return ['html' => document_render($definition, $data, ['editor' => true]), 'source' => $source, 'notice' => $notice];
}
