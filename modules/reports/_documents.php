<?php
defined('APP_ROOT') || exit;
require_once APP_ROOT . '/app/lib/ProductionContact.php';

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
    return ['styles' => ['font' => 'sans-serif', 'size' => 12, 'accent' => '#066fd1', 'align' => 'left'] + document_style_defaults(true),
        'blocks' => [
            ['type' => 'heading', 'text' => $title],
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
        'column_widths' => [50, 14, 18, 18], 'cell_padding' => 8, 'cell_spacing' => 0,
        'row_height' => 0, 'alternate_rows' => $modern, 'row_background' => '#ffffff',
        'alternate_background' => '#f3f6fa', 'category_background' => '#f0f2f5',
        'category_color' => '#066fd1', 'table_header_background' => $modern ? '#182433' : '#ffffff',
        'table_header_color' => $modern ? '#ffffff' : '#182433',
        'header_box' => $modern, 'header_background' => '#edf4fc', 'header_color' => '#066fd1',
    ];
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
    $widths = $extra['column_widths'];
    if (!is_array($widths) || !array_is_list($widths) || count($widths) !== 4) {
        throw new InvalidArgumentException('Provide all four column widths.');
    }
    foreach ($widths as $width) {
        if (!is_numeric($width) || (float) $width != (int) $width || (int) $width < 5 || (int) $width > 85) {
            throw new InvalidArgumentException('Column widths must be whole percentages between 5 and 85.');
        }
    }
    $extra['column_widths'] = array_map('intval', $widths);
    if (array_sum($extra['column_widths']) !== 100) {
        throw new InvalidArgumentException('Column widths must total 100%.');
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
        $blocks[] = ['type' => $block['type'], 'text' => $block['text']];
    }
    if ($items !== 1) {
        throw new InvalidArgumentException('Keep exactly one equipment block so every document includes grouped quantities.');
    }
    return ['styles' => ['font' => $s['font'], 'size' => (int) $s['size'], 'accent' => strtolower($s['accent']), 'align' => $s['align']] + $extra, 'blocks' => $blocks];
}

function document_template(string $key): array
{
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

function document_rows(array $rows, array $categories, bool $finance): array
{
    $grouped = [];
    foreach ($rows as $r) {
        $quantity = max(0, (int) ($r['quantity'] ?? 0));
        if (!$quantity) {
            continue;
        }
        $category = array_key_exists('category_name', $r)
            ? ((string) $r['category_name'] ?: 'Uncategorised')
            : document_categories($categories, (int) ($r['category_id'] ?? 0));
        $cost = $finance ? max(0, (float) ($r['unit_cost'] ?? 0)) : null;
        $key = json_encode([$category, (int) $r['asset_type_id'], $cost]);
        if (!isset($grouped[$key])) {
            $grouped[$key] = ['category' => $category, 'name' => (string) $r['name'], 'quantity' => 0, 'unit_cost' => $cost, 'details' => []];
        }
        $grouped[$key]['quantity'] += $quantity;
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
    if (!can('reports.view')) {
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
    $finance = can('projects.finance');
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
        foreach ($lines as $line) {
            $type = DB::one('SELECT id AS asset_type_id,name,category_id FROM asset_types WHERE id=?', [(int) ($line['asset_type_id'] ?? 0)]);
            $type ??= ['asset_type_id' => (int) ($line['asset_type_id'] ?? 0), 'name' => $line['name'] ?? 'Removed product', 'category_id' => 0];
            $type['name'] = $line['name'] ?? $type['name'];
            if (array_key_exists('category_name', $line)) {
                $type['category_name'] = $line['category_name'];
            }
            $rows[] = $type + ['quantity' => (int) ($line['required_quantity'] ?? 0) + (int) ($line['spare_quantity'] ?? 0), 'unit_cost' => $line['rental_price'] ?? 0,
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
        'contact_label' => ProductionContact::label(), 'business' => setting('business.name', 'RMS'),
        'dates' => fmt_date($project['start_at'], true) . ' – ' . fmt_date($project['end_at'], true),
        'reference' => $reference, 'barcode' => $order['barcode'] ?? '', 'finance' => $finance, 'rows' => document_rows($rows, $categories, $finance),
        'currency' => setting('business.currency_symbol', '£')];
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

function document_render(array $definition, array $data): string
{
    $definition = document_definition($definition);
    $s = $definition['styles'];
    $html = '<article class="document-paper" style="font-family:' . $s['font'] . ';font-size:' . $s['size'] . 'pt;--doc-accent:' . $s['accent'] . ';text-align:' . $s['align'] . '">';
    $total = 0;
    $quantity = 0;
    foreach ($data['rows'] as $r) {
        $quantity += $r['quantity'];
        $total += $r['quantity'] * ($r['unit_cost'] ?? 0);
    }
    foreach ($definition['blocks'] as $b) {
        $text = e(document_text($b['text'], $data));
        switch ($b['type']) {
            case 'heading':
                $html .= '<h1 style="color:' . $s['header_color'] . ';'
                    . ($s['header_box'] ? 'background:' . $s['header_background'] . ';border:1px solid ' . $s['accent'] . ';border-radius:8px;padding:16px 20px;' : '')
                    . '">' . $text . '</h1>';
                break;
            case 'text': $html .= '<p class="document-text">' . nl2br($text) . '</p>'; break;
            case 'details':
                $html .= '<p><strong>' . e($data['business']) . '</strong><br>' . e($data['show'])
                    . '<br><strong>' . e($data['contact_label'] ?? ProductionContact::label()) . ':</strong> '
                    . e($data['contact'] ?? $data['client'] ?? '') . '<br>' . e($data['dates']) . '<br>' . e($data['reference']) . '</p>';
                break;
            case 'barcode':
                $value = (string) ($data['barcode'] ?? '');
                $uri = document_barcode_uri($value);
                $html .= '<div class="document-barcode"><strong>' . $text . '</strong><br>'
                    . ($uri !== '' ? '<img src="' . e($uri) . '" alt="' . e('PDF417 show barcode ' . $value) . '" style="max-width:100%;height:100px"><br><span>' . e($value) . '</span>' : ($value === '' ? 'Show barcode is not assigned.' : 'PDF417 is unavailable. Install the locked Composer dependencies.'))
                    . '</div>';
                break;
            case 'items':
                $cell = 'padding:' . $s['cell_padding'] . 'px;height:' . $s['row_height'] . 'px;';
                $html .= '<h2>' . $text . '</h2><table style="table-layout:fixed;border-collapse:' . ($s['cell_spacing'] ? 'separate' : 'collapse') . ';border-spacing:' . $s['cell_spacing'] . 'px"><colgroup>';
                foreach ($s['column_widths'] as $width) {
                    $html .= '<col style="width:' . $width . '%">';
                }
                $html .= '</colgroup><thead><tr>';
                foreach (['Equipment', 'Total qty', 'Unit cost', 'Line total'] as $label) {
                    $html .= '<th style="' . $cell . 'background:' . $s['table_header_background'] . ';color:' . $s['table_header_color'] . '">' . $label . '</th>';
                }
                $html .= '</tr></thead><tbody>';
                $category = null;
                $rowIndex = 0;
                foreach ($data['rows'] as $r) {
                    if ($category !== $r['category']) {
                        $category = $r['category'];
                        $html .= '<tr class="document-category"><th colspan="4" style="' . $cell . 'background:' . $s['category_background'] . ';color:' . $s['category_color'] . '">' . e($category) . '</th></tr>';
                    }
                    $details = empty($r['details']) ? '' : '<br><small>' . implode('<br>', array_map('e', $r['details'])) . '</small>';
                    $background = $s['alternate_rows'] && $rowIndex++ % 2 ? $s['alternate_background'] : $s['row_background'];
                    $html .= '<tr class="document-item">';
                    foreach ([e($r['name']) . $details, (string) $r['quantity'], $r['unit_cost'] === null ? 'Restricted' : e(money($r['unit_cost'])), $r['unit_cost'] === null ? 'Restricted' : e(money($r['unit_cost'] * $r['quantity']))] as $value) {
                        $html .= '<td style="' . $cell . 'background:' . $background . '">' . $value . '</td>';
                    }
                    $html .= '</tr>';
                }
                if (!$data['rows']) {
                    $html .= '<tr><td colspan="4" style="' . $cell . 'background:' . $s['row_background'] . '">No equipment recorded.</td></tr>';
                }
                $html .= '</tbody></table>';
                break;
            case 'totals':
                $html .= '<p><strong>Total quantity: ' . $quantity . ($data['finance'] ? ' · Line total: ' . e(money($total)) : '') . '</strong></p>';
                break;
            case 'signature': $html .= '<p class="document-signature">' . $text . ' __________________________________</p>'; break;
        }
    }
    return $html . '</article>';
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
    fputcsv($out, ['Category', 'Equipment', 'Total quantity', 'Unit cost', 'Line total']);
    foreach ($data['rows'] as $r) {
        $name = $r['name'] . (empty($r['details']) ? '' : ' · ' . implode('; ', $r['details']));
        fputcsv($out, [$safe($r['category']), $safe($name), $r['quantity'], $r['unit_cost'] ?? '', $r['unit_cost'] === null ? '' : round($r['quantity'] * $r['unit_cost'], 2)]);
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
        . '@page{margin:15mm}body{margin:0}.document-paper{font-family:"' . $font . '"!important;border:0;padding:0}'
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
