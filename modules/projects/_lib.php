<?php
defined('APP_ROOT') || exit;
require_once APP_ROOT . '/app/lib/ProductionContact.php';

/**
 * Shared helpers for the Projects module (never routable: starts with "_").
 * Function names are prefixed with "projects_" to avoid collisions.
 */

/** Full project row; client_name is a legacy document snapshot alias for the contact. */
function projects_load(int $id, bool $withDeleted = false): ?array
{
    return DB::one(
        'SELECT p.*, s.name AS status_name, s.color AS status_color, s.assets_released, s.is_cancelled,
                t.name AS type_name, t.color AS type_color,
                COALESCE(t.uses_assets, 1) AS uses_assets,
                COALESCE(t.uses_finance, 1) AS uses_finance, COALESCE(t.uses_files, 1) AS uses_files,
                p.contact_name AS client_name, l.name AS location_name, l.address AS location_address,
                m.first_name, m.last_name, m.color, m.email AS manager_email, m.phone AS manager_phone,
                pp.name AS parent_name, cb.first_name AS cb_first, cb.last_name AS cb_last
           FROM projects p
      LEFT JOIN project_statuses s ON s.id = p.status_id
      LEFT JOIN project_types t ON t.id = p.type_id
      LEFT JOIN locations l ON l.id = p.location_id
      LEFT JOIN users m ON m.id = p.manager_id
      LEFT JOIN projects pp ON pp.id = p.parent_id
      LEFT JOIN users cb ON cb.id = p.created_by
          WHERE p.id = ?' . ($withDeleted ? '' : ' AND p.deleted_at IS NULL'),
        [$id]
    );
}

/** "12 Jan 2026 – 14 Jan 2026" (single date when start/end are the same day). */
function projects_date_range(?string $start, ?string $end, bool $time = false): string
{
    if (!$start && !$end) {
        return 'No dates';
    }
    if ($start && $end && substr($start, 0, 10) === substr($end, 0, 10)) {
        return fmt_date($start) . ($time ? ' ' . substr($start, 11, 5) . '–' . substr($end, 11, 5) : '');
    }
    return fmt_date($start, $time) . ' – ' . fmt_date($end, $time);
}

/** Coloured status badge (handles projects without a status). */
function projects_status_badge(?string $name, ?string $color): string
{
    return $name ? badge($name, $color) : badge('No status', '#868e96');
}

/** [id => [label, color, sub]] for project_statuses. */
function projects_status_options(): array
{
    $out = [];
    foreach (DB::all('SELECT * FROM project_statuses ORDER BY sort_order, name') as $s) {
        $out[$s['id']] = ['label' => $s['name'], 'color' => $s['color'], 'sub' => $s['description']];
    }
    return $out;
}

/** Locations as an indented tree ("Parent › Child"). */
function projects_location_options(?int $excludeId = null, ?int $keep = null, bool $forParent = false): array
{
    $rows = DB::all('SELECT id, name, parent_id, archived FROM locations ORDER BY name');
    $byId = array_column($rows, null, 'id');
    $out = [];
    foreach ($rows as $r) {
        if ($excludeId && projects_location_is_within((int) $r['id'], $excludeId, $byId)) {
            continue;
        }
        if ($r['archived'] && (int) $r['id'] !== (int) $keep) {
            continue;
        }
        if ($forParent && projects_location_parent_error((int) $r['id'], (int) $excludeId, $byId) !== null) {
            if ((int) $r['id'] === (int) $keep) {
                $out[$r['id']] = ['label' => projects_location_path((int) $r['id'], $byId) . ' (invalid parent — choose another)', 'disabled' => true];
            }
            continue;
        }
        $out[$r['id']] = ['label' => projects_location_path((int) $r['id'], $byId), 'icon' => 'map-pin'];
    }
    if ($forParent && $keep && !isset($out[$keep])) {
        $out[$keep] = ['label' => (isset($byId[$keep]) ? projects_location_path($keep, $byId) : 'Missing location #' . $keep) . ' (invalid parent — choose another)', 'disabled' => true];
    }
    uasort($out, fn ($a, $b) => strcasecmp($a['label'], $b['label']));
    return $out;
}

/** True when $id is $ancestorId or one of its descendants. */
function projects_location_is_within(int $id, int $ancestorId, array $byId): bool
{
    $seen = [];
    while ($id && !isset($seen[$id])) {
        $seen[$id] = true;
        if ($id === $ancestorId) {
            return true;
        }
        $id = (int) ($byId[$id]['parent_id'] ?? 0);
    }
    return false;
}

function projects_location_path(int $id, array $byId): string
{
    $parts = [];
    $seen = [];
    while ($id && isset($byId[$id]) && !isset($seen[$id])) {
        $seen[$id] = true;
        array_unshift($parts, $byId[$id]['name']);
        $id = (int) $byId[$id]['parent_id'];
    }
    return implode(' › ', $parts);
}

/** A null depth denotes a missing ancestor or a cycle in legacy data. */
function projects_location_depth(int $id, array $byId): ?int
{
    $seen = [];
    while ($id) {
        if (!isset($byId[$id]) || isset($seen[$id])) {
            return null;
        }
        $seen[$id] = true;
        $id = (int) $byId[$id]['parent_id'];
    }
    return count($seen);
}

/** Validate the proposed ancestry and the entire existing subtree, not just this row. */
function projects_location_parent_error(?int $parentId, int $locationId, array $byId): ?string
{
    if ($parentId && !isset($byId[$parentId])) {
        return 'That parent location no longer exists.';
    }
    if ($parentId && $locationId && projects_location_is_within($parentId, $locationId, $byId)) {
        return 'A location cannot sit inside itself or one of its children.';
    }
    $depth = $parentId ? projects_location_depth($parentId, $byId) : 0;
    if ($depth === null) {
        return 'That parent has a missing ancestor or a cycle. Repair its hierarchy first.';
    }
    $children = [];
    foreach ($byId as $row) {
        if ((int) $row['id'] !== $locationId) {
            $children[(int) $row['parent_id']][] = (int) $row['id'];
        }
    }
    $pending = [[$locationId, $depth + 1]];
    while ($pending) {
        [$id, $level] = array_pop($pending);
        if ($level > 3) {
            return 'Locations allow at most three levels (location, child, grandchild). Move deeper children first.';
        }
        if ($id) {
            foreach ($children[$id] ?? [] as $childId) {
                $pending[] = [$childId, $level + 1];
            }
        }
    }
    return null;
}

/** Preorder all rows before filtering/paging; never drop orphaned or cyclic legacy rows. */
function projects_location_tree(array $rows): array
{
    $byId = array_column($rows, null, 'id');
    $children = [];
    $roots = [];
    foreach ($rows as $row) {
        $parent = (int) $row['parent_id'];
        if (!$parent || !isset($byId[$parent])) {
            $roots[] = (int) $row['id'];
        } else {
            $children[$parent][] = (int) $row['id'];
        }
    }
    $out = [];
    $seen = [];
    // The second pass recovers components without a root (cycles).
    foreach ([$roots, array_keys($byId)] as $starts) {
        foreach ($starts as $start) {
            $pending = [[$start, 1]];
            while ($pending) {
                [$id, $level] = array_pop($pending);
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
                $row = $byId[$id];
                $depth = projects_location_depth($id, $byId);
                $row['tree_level'] = $depth ?? $level;
                $row['tree_warning'] = $depth === null ? 'Missing ancestor or cycle — repair hierarchy' : ($depth > 3 ? 'Legacy location exceeds three levels — move to repair' : '');
                $row['tree_path'] = projects_location_path($id, $byId);
                $out[] = $row;
                foreach (array_reverse($children[$id] ?? []) as $childId) {
                    $pending[] = [$childId, $level + 1];
                }
            }
        }
    }
    return $out;
}

/** Slice matching rows only after tree ordering; ancestors remain available as path context. */
function projects_location_page(array $rows, int $page = 1, int $perPage = 25): array
{
    $rows = array_values(array_filter(projects_location_tree($rows), fn ($row) => !empty($row['location_matches'])));
    $perPage = max(5, min(200, $perPage));
    $total = count($rows);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(1, min($pages, $page));
    return ['rows' => array_slice($rows, ($page - 1) * $perPage, $perPage)] + compact('total', 'page', 'pages') + ['per_page' => $perPage];
}

/** Validate inline location creation without truncating submitted data. */
function projects_location_creation_data(): array
{
    $data = [];
    $errors = [];
    foreach (['name' => 190, 'address' => 2000, 'phone' => 50, 'notes' => 20000] as $field => $limit) {
        $raw = $_POST[$field] ?? '';
        if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8') || mb_strlen($raw) > $limit) {
            $errors[$field] = 'Please enter a valid ' . $field . ' (up to ' . $limit . ' characters).';
            $raw = '';
        }
        $value = trim($raw);
        $data[$field] = $value !== '' ? $value : null;
    }
    if ($data['name'] === null && !isset($errors['name'])) {
        $errors['name'] = 'Please enter a location name.';
    }
    $rawParent = $_POST['parent_id'] ?? '';
    $data['parent_id'] = null;
    if ($rawParent !== '') {
        if (!is_string($rawParent) || !ctype_digit($rawParent) || strlen($rawParent) > 10 || (int) $rawParent < 1) {
            $errors['parent_id'] = 'Please choose a valid parent location.';
        } elseif (!DB::value('SELECT id FROM locations WHERE id = ? AND archived = 0', [(int) $rawParent])) {
            $errors['parent_id'] = 'That parent location is unavailable.';
        } else {
            $data['parent_id'] = (int) $rawParent;
            $error = projects_location_parent_error($data['parent_id'], 0, array_column(DB::all('SELECT id, parent_id FROM locations'), null, 'id'));
            if ($error !== null) {
                $errors['parent_id'] = $error;
            }
        }
    }
    return [$data, $errors];
}

/** Other projects usable as a parent. */
function projects_parent_options(int $excludeId = 0): array
{
    $out = [];
    foreach (DB::all(
        'SELECT p.id, p.name, p.start_at, s.color FROM projects p LEFT JOIN project_statuses s ON s.id = p.status_id
          WHERE p.deleted_at IS NULL AND p.id <> ? AND (p.parent_id IS NULL OR p.parent_id <> ?)
          ORDER BY p.start_at DESC, p.name LIMIT 500',
        [$excludeId, $excludeId]
    ) as $p) {
        $out[$p['id']] = ['label' => $p['name'], 'color' => $p['color'], 'sub' => fmt_date($p['start_at'])];
    }
    return $out;
}

/** Audit rows for a project (newest first). */
function projects_audit(int $projectId, int $limit = 100): array
{
    return DB::all(
        'SELECT a.*, u.first_name, u.last_name, u.color FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
          WHERE a.entity_type = ? AND a.entity_id = ? ORDER BY a.id DESC LIMIT ' . max(1, min(500, $limit)),
        ['project', $projectId]
    );
}

/** Human label + icon + colour for an audit action. */
function projects_audit_meta(string $action): array
{
    $map = [
        'project.create'      => ['Created the project', 'plus', '#2fb344'],
        'project.update'      => ['Edited details', 'edit', '#066fd1'],
        'project.status'      => ['Changed status', 'flag', '#ae3ec9'],
        'project.duplicate'   => ['Duplicated project', 'copy', '#4263eb'],
        'project.archive'     => ['Archived project', 'archive', '#868e96'],
        'project.unarchive'   => ['Restored project', 'archive-off', '#868e96'],
        'project.delete'      => ['Deleted project', 'trash', '#d63939'],
        'project.asset_add'   => ['Added assets', 'package-import', '#2fb344'],
        'project.asset_update'=> ['Updated an asset line', 'package', '#066fd1'],
        'project.asset_status'=> ['Changed assignment status', 'package', '#f59f00'],
        'project.asset_bulk'  => ['Bulk updated assets', 'packages', '#f59f00'],
        'project.asset_remove'=> ['Removed assets', 'package-export', '#d63939'],
        'project.payment_add' => ['Recorded a payment', 'cash', '#2fb344'],
        'project.payment_delete' => ['Deleted a payment', 'cash-off', '#d63939'],
        'project.note_add'    => ['Added a note', 'note', '#4299e1'],
        'project.note_delete' => ['Deleted a note', 'note-off', '#d63939'],
        'sort'                => ['Re-ordered a list', 'arrows-sort', '#868e96'],
    ];
    return $map[$action] ?? [ucfirst(str_replace(['project.', '_'], ['', ' '], $action)), 'point', '#868e96'];
}

/** Short summary of the audit details JSON. */
function projects_audit_details(?string $json): string
{
    if (!$json) {
        return '';
    }
    $d = json_decode($json, true);
    if (!is_array($d)) {
        return truncate($json, 120);
    }
    $parts = [];
    foreach ($d as $k => $v) {
        if ($k === 'ids') {
            continue;
        }
        if (is_array($v)) {
            $v = implode(', ', array_map(fn ($x) => is_scalar($x) ? (string) $x : json_encode($x), $v));
        }
        $parts[] = str_replace('_', ' ', (string) $k) . ': ' . (is_bool($v) ? ($v ? 'yes' : 'no') : (string) $v);
    }
    return truncate(implode(' · ', $parts), 160);
}

/** Compact auto-submitting GET filter select (Tom Select). $options as for form_select(). */
function projects_filter_select(string $name, array $options, mixed $selected, string $allLabel, string $class = ''): string
{
    $html = '<select name="' . e($name) . '" class="form-select ' . e($class) . '" data-submit-on-change="1" aria-label="' . e($allLabel) . '">'
        . '<option value="">' . e($allLabel) . '</option>';
    foreach ($options as $value => $opt) {
        $lbl = is_array($opt) ? ($opt['label'] ?? '') : $opt;
        $data = [];
        if (is_array($opt)) {
            if (!empty($opt['color'])) {
                $data['data-color'] = hex_color($opt['color']);
            }
            if (!empty($opt['icon'])) {
                $data['data-icon'] = preg_replace('/[^a-z0-9-]/', '', $opt['icon']);
            }
        }
        $html .= '<option' . attrs(['value' => (string) $value, 'selected' => (string) $selected === (string) $value] + $data) . '>' . e($lbl) . '</option>';
    }
    return $html . '</select>';
}

/** Y-m-d from the query string or null. */
function projects_date_query(string $key): ?string
{
    $v = query($key);
    if (!is_string($v) || $v === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : null;
}

/** Payment type labels/icons/colours. */
function projects_payment_types(): array
{
    return [
        'received' => ['label' => 'Payment received', 'icon' => 'cash', 'color' => '#2fb344'],
        'sale'     => ['label' => 'Sale', 'icon' => 'shopping-cart', 'color' => '#066fd1'],
        'subhire'  => ['label' => 'Sub-hire', 'icon' => 'truck', 'color' => '#f76707'],
        'staff'    => ['label' => 'Staff cost', 'icon' => 'user-dollar', 'color' => '#ae3ec9'],
    ];
}

/**
 * Small nonce'd script: Bootstrap modals with [data-fill-modal] are filled from
 * the triggering button's data-fill JSON ({fieldName: value}) and data-fill-title.
 */
function projects_modal_fill_script(): string
{
    static $done = false;
    if ($done) {
        return '';
    }
    $done = true;
    return '<script nonce="' . e(csp_nonce()) . '">'
        . "document.addEventListener('show.bs.modal',function(e){var m=e.target;if(!m.hasAttribute('data-fill-modal'))return;var b=e.relatedTarget;if(!b)return;"
        . "var d={};try{d=JSON.parse(b.getAttribute('data-fill')||'{}')}catch(x){}"
        . "var t=m.querySelector('[data-fill-title]');if(t&&b.getAttribute('data-fill-title'))t.textContent=b.getAttribute('data-fill-title');"
        . "Object.keys(d).forEach(function(k){var v=d[k];var cb=m.querySelector('input[type=checkbox][name=\"'+k+'\"]');"
        . "if(cb){cb.checked=!!(v&&v!=='0');return;}var el=m.querySelector('[name=\"'+k+'\"]');if(!el)return;"
        . "var val=v==null?'':String(v);if(el.tomselect){el.tomselect.setValue(val,true);}else{el.value=val;}"
        . "if(el.hasAttribute('data-coloris')){el.dispatchEvent(new Event('input',{bubbles:true}));}"
        . "if(el.matches('textarea')){el.dispatchEvent(new Event('input',{bubbles:true}));}});});"
        . '</script>';
}

/** data-fill attributes for a modal trigger button. */
function projects_fill_attrs(string $target, array $data, string $title = ''): string
{
    return 'data-bs-toggle="modal" data-bs-target="' . e($target) . '" data-fill="' . e(json_encode($data, JSON_UNESCAPED_UNICODE)) . '"'
        . ($title !== '' ? ' data-fill-title="' . e($title) . '"' : '');
}
