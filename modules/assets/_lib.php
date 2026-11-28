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

/** Remote Tom Select endpoint for asset lookups (app/pages/search.php). */
function assets_remote_url(): string
{
    return url('search', ['format' => 'json', 'type' => 'assets']);
}

/** "A-0042" -> "A-0043"; tags without a numeric tail get "-2", "-3"… Always returns a free tag. */
function assets_increment_tag(string $tag): string
{
    if (preg_match('/^(.*?)(\d+)$/', $tag, $m)) {
        $candidate = $m[1] . str_pad((string) ((int) $m[2] + 1), strlen($m[2]), '0', STR_PAD_LEFT);
    } else {
        $candidate = $tag . '-2';
    }
    $candidate = mb_substr($candidate, 0, 60);
    return DB::value('SELECT 1 FROM assets WHERE tag = ?', [$candidate]) ? assets_increment_tag($candidate) : $candidate;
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
        . '<input' . attrs(['type' => $o['type'] ?? 'text', 'name' => $name, 'id' => $id, 'value' => (string) $value, 'class' => 'form-control', 'required' => !empty($o['required']), 'maxlength' => $o['maxlength'] ?? 190, 'placeholder' => $o['placeholder'] ?? null]) . '></div>';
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
