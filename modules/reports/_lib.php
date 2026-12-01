<?php
defined('APP_ROOT') || exit;
require_once APP_ROOT . '/app/lib/ProductionContact.php';

/* ==========================================================================
 * Reports framework
 *
 * Every report is a PHP file in modules/reports/_definitions/<slug>.php that
 * returns an array (see _definitions/README.md for the full contract):
 *
 *   return [
 *       'title' => '…', 'description' => '…', 'category' => 'Projects',
 *       'icon' => 'chart-pie', 'color' => '#066fd1', 'permission' => 'reports.view',
 *       'filters' => [ ['type' => 'daterange', 'name' => 'period', 'label' => 'Period', 'default' => fn () => report_this_month()], … ],
 *       'run' => function (array $f): array { return ['columns' => [...], 'rows' => [...]]; },
 *   ];
 *
 * The folder starts with "_" so it is never routable.
 * ======================================================================== */

const REPORT_SLUG_RE = '/^[a-z0-9][a-z0-9-]{1,60}$/';
const REPORT_FILTER_TYPES = ['date', 'daterange', 'select', 'multiselect', 'text', 'switch'];
const REPORT_COLUMN_TYPES = ['text', 'money', 'date', 'datetime', 'number', 'badge', 'link', 'percent'];
const REPORT_RESERVED_PARAMS = ['r', 'export', 'sort', 'dir', 'page', '_route', '_csrf', 'action'];

/** Category meta (icon + colour). Unknown categories fall back to the reports colour. */
function reports_categories(): array
{
    $mc = fn (string $key, string $fallback) => module($key)['color'] ?? $fallback;
    return [
        'Projects'    => ['icon' => 'calendar-event', 'color' => $mc('projects', '#066fd1')],
        'Finance'     => ['icon' => 'coin',           'color' => '#0ca678'],
        'Assets'      => ['icon' => 'packages',       'color' => $mc('assets', '#2fb344')],
        'Maintenance' => ['icon' => 'tool',           'color' => $mc('maintenance', '#f76707')],
        'People'      => ['icon' => 'users',          'color' => $mc('people', '#d6336c')],
    ];
}

function report_category_meta(string $category): array
{
    return reports_categories()[$category] ?? ['icon' => 'chart-bar', 'color' => module_color('reports')];
}

/** All valid report definitions keyed by slug, sorted by category then title. */
function reports_all(): array
{
    static $all = null;
    if ($all !== null) {
        return $all;
    }
    $all = [];
    foreach (glob(__DIR__ . '/_definitions/*.php') ?: [] as $file) {
        $slug = basename($file, '.php');
        if (!preg_match(REPORT_SLUG_RE, $slug)) {
            continue;
        }
        try {
            $def = (static fn (string $__f) => require $__f)($file);
            $all[$slug] = report_normalise($slug, $def);
        } catch (Throwable $e) {
            error_log('Report definition ' . $slug . ' is invalid: ' . $e->getMessage());
        }
    }
    $order = array_flip(array_keys(reports_categories()));
    uasort($all, fn ($a, $b) => [($order[$a['category']] ?? 99), $a['category'], $a['title']] <=> [($order[$b['category']] ?? 99), $b['category'], $b['title']]);
    return $all;
}

/** Validate a definition and fill in defaults. Throws on an invalid definition. */
function report_normalise(string $slug, mixed $def): array
{
    if (!is_array($def) || empty($def['title']) || !isset($def['run']) || !is_callable($def['run'])) {
        throw new InvalidArgumentException('Definitions must return an array with a title and a callable "run".');
    }
    if (isset($def['slug']) && $def['slug'] !== $slug) {
        throw new InvalidArgumentException('Slug must match the file name.');
    }
    $category = (string) ($def['category'] ?? 'Other');
    $meta = report_category_meta($category);
    $filters = [];
    foreach ($def['filters'] ?? [] as $f) {
        if (!is_array($f) || !in_array($f['type'] ?? '', REPORT_FILTER_TYPES, true)) {
            throw new InvalidArgumentException('Unknown filter type.');
        }
        $name = (string) ($f['name'] ?? '');
        if (!preg_match('/^[a-z][a-z0-9_]{0,30}$/', $name) || in_array($name, REPORT_RESERVED_PARAMS, true)) {
            throw new InvalidArgumentException('Invalid filter name "' . $name . '".');
        }
        $filters[$name] = $f + ['label' => ucfirst(str_replace('_', ' ', $name)), 'default' => null, 'options' => [], 'col' => null, 'hint' => ''];
    }
    return [
        'slug'        => $slug,
        'title'       => (string) $def['title'],
        'description' => (string) ($def['description'] ?? ''),
        'category'    => $category,
        'icon'        => preg_replace('/[^a-z0-9-]/', '', (string) ($def['icon'] ?? $meta['icon'])),
        'color'       => hex_color($def['color'] ?? null, $meta['color']),
        'permission'  => (string) ($def['permission'] ?? 'reports.view'),
        'financial'   => (bool) ($def['financial'] ?? in_array($def['permission'] ?? '', ['projects.finance', 'reports.finance'], true)),
        'dataset_permission' => (string) ($def['dataset_permission'] ?? match ($category) {
            'Assets' => 'assets.view', 'Maintenance' => 'maintenance.view', 'Projects', 'Finance' => 'projects.view', default => 'reports.view',
        }),
        'filters'     => $filters,
        'run'         => $def['run'],
    ];
}

function report_get(string $slug): ?array
{
    return preg_match(REPORT_SLUG_RE, $slug) ? (reports_all()[$slug] ?? null) : null;
}

/** Reports the current user may run. */
function reports_visible(): array
{
    return array_filter(reports_all(), 'report_can_run');
}

function report_can_run(array $definition): bool
{
    return can('reports.view') && can($definition['permission']) && can($definition['dataset_permission'] ?? 'reports.view')
        && (empty($definition['financial']) || values_enabled());
}

function report_url(string $slug, array $query = []): string
{
    return url('reports/run', ['r' => $slug] + $query);
}

/* ---------------------------------------------------------------------------
 * Filters
 * ------------------------------------------------------------------------- */

function report_filter_options(array $f): array
{
    $o = $f['options'] ?? [];
    return is_callable($o) ? (array) $o() : (array) $o;
}

function report_filter_default(array $f): mixed
{
    $d = $f['default'] ?? null;
    return $d instanceof Closure ? $d() : $d;
}

/** Y-m-d from a GET param, or null. */
function report_get_date(string $key): ?string
{
    $v = $_GET[$key] ?? '';
    if (!is_string($v) || trim($v) === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', trim($v));
    return $d && $d->format('Y-m-d') === trim($v) ? $d->format('Y-m-d') : null;
}

/**
 * Read + sanitise every filter of $def from the query string.
 * Values: date => ?Y-m-d, daterange => ['from' => ?Y-m-d, 'to' => ?Y-m-d],
 * select => ?string (an option key), multiselect => string[], text => string, switch => bool.
 */
function report_filter_values(array $def): array
{
    $out = [];
    foreach ($def['filters'] as $name => $f) {
        $default = report_filter_default($f);
        switch ($f['type']) {
            case 'date':
                $out[$name] = array_key_exists($name, $_GET) ? report_get_date($name) : ($default ?: null);
                break;
            case 'daterange':
                $submitted = array_key_exists($name . '_from', $_GET) || array_key_exists($name . '_to', $_GET);
                $from = $submitted ? report_get_date($name . '_from') : ($default['from'] ?? null);
                $to = $submitted ? report_get_date($name . '_to') : ($default['to'] ?? null);
                if ($from && $to && $from > $to) {
                    [$from, $to] = [$to, $from];
                }
                $out[$name] = ['from' => $from, 'to' => $to];
                break;
            case 'select':
                $keys = array_map('strval', array_keys(report_filter_options($f)));
                $v = $_GET[$name] ?? null;
                if (is_string($v)) {
                    $out[$name] = in_array($v, $keys, true) ? $v : null;
                } else {
                    $out[$name] = $default !== null && in_array((string) $default, $keys, true) ? (string) $default : null;
                }
                break;
            case 'multiselect':
                $keys = array_map('strval', array_keys(report_filter_options($f)));
                $v = $_GET[$name] ?? null;
                $vals = is_array($v) ? $v : (array_key_exists($name . '_sent', $_GET) ? [] : (array) ($default ?? []));
                $vals = array_map('strval', array_filter($vals, 'is_scalar'));
                $out[$name] = array_values(array_unique(array_filter($vals, fn ($x) => in_array($x, $keys, true))));
                break;
            case 'text':
                $out[$name] = array_key_exists($name, $_GET) ? str_in($name, 100, 'get') : (string) ($default ?? '');
                break;
            case 'switch':
                $v = $_GET[$name] ?? null;
                $out[$name] = is_string($v) ? in_array($v, ['1', 'on'], true) : (bool) $default;
                break;
        }
    }
    return $out;
}

/** Query-string representation of filter values (for links / recent runs). */
function report_filter_query(array $def, array $values): array
{
    $q = [];
    foreach ($def['filters'] as $name => $f) {
        $v = $values[$name] ?? null;
        switch ($f['type']) {
            case 'daterange':
                $q[$name . '_from'] = $v['from'] ?? '';
                $q[$name . '_to'] = $v['to'] ?? '';
                break;
            case 'multiselect':
                $q[$name] = $v ?: [];
                $q[$name . '_sent'] = '1';
                break;
            case 'switch':
                $q[$name] = $v ? '1' : '0';
                break;
            default:
                $q[$name] = (string) ($v ?? '');
        }
    }
    return $q;
}

/** Preserve normalized filters and sorting in the print/PDF form. */
function report_print_inputs(array $def, array $values): string
{
    $params = ['r' => $def['slug']] + report_filter_query($def, $values);
    foreach (['sort', 'dir'] as $param) {
        if (is_string(query($param)) && query($param) !== '') {
            $params[$param] = query($param);
        }
    }
    $html = '';
    foreach ($params as $param => $value) {
        if (is_array($value)) {
            foreach ($value as $item) {
                $html .= '<input type="hidden" name="' . e($param) . '[]" value="' . e((string) $item) . '">';
            }
        } else {
            $html .= '<input type="hidden" name="' . e($param) . '" value="' . e((string) $value) . '">';
        }
    }
    return $html;
}

/** Render the filter fields using the shared form_* helpers. */
function report_filter_fields(array $def, array $values): string
{
    $html = '<div class="row">';
    foreach ($def['filters'] as $name => $f) {
        $v = $values[$name] ?? null;
        $col = $f['col'] ?? ($f['type'] === 'daterange' ? 'col-md-6 col-lg-4' : 'col-md-6 col-lg-3');
        $o = $f['hint'] ? ['hint' => $f['hint']] : [];
        $html .= '<div class="' . e($col) . '">';
        switch ($f['type']) {
            case 'date':
                $html .= form_date($name, $f['label'], $v, $o);
                break;
            case 'daterange':
                $html .= '<label class="form-label">' . e($f['label']) . '</label><div class="row g-2">'
                    . '<div class="col-6">' . form_date($name . '_from', '', $v['from'] ?? '', ['hint' => 'From']) . '</div>'
                    . '<div class="col-6">' . form_date($name . '_to', '', $v['to'] ?? '', ['hint' => 'To']) . '</div></div>';
                break;
            case 'select':
                $o += array_key_exists('empty', $f) && $f['empty'] === null ? [] : ['empty' => $f['empty'] ?? '— Any —'];
                $html .= form_select($name, $f['label'], report_filter_options($f), $v, $o);
                break;
            case 'multiselect':
                $html .= '<input type="hidden" name="' . e($name) . '_sent" value="1">'
                    . form_select($name, $f['label'], report_filter_options($f), $v ?: [], $o + ['multiple' => true, 'placeholder' => $f['placeholder'] ?? 'Any']);
                break;
            case 'text':
                $html .= form_input($name, $f['label'], $v, $o + ['icon' => 'search', 'maxlength' => 100, 'placeholder' => $f['placeholder'] ?? null]);
                break;
            case 'switch':
                $html .= '<label class="form-label d-none d-md-block">&nbsp;</label>' . form_switch($name, $f['label'], (bool) $v, $o);
                break;
        }
        $html .= '</div>';
    }
    return $html . '</div>';
}

/** Human summary of the active filters (shown when printing + in recent runs). */
function report_filter_summary(array $def, array $values): string
{
    $parts = [];
    foreach ($def['filters'] as $name => $f) {
        $v = $values[$name] ?? null;
        $txt = match ($f['type']) {
            'date'        => $v ? fmt_date($v) : '',
            'daterange'   => ($v['from'] || $v['to']) ? fmt_date($v['from']) . ' – ' . fmt_date($v['to']) : '',
            'select'      => $v !== null ? report_option_label(report_filter_options($f)[$v] ?? $v) : '',
            'multiselect' => $v ? implode(', ', array_map(fn ($k) => report_option_label(report_filter_options($f)[$k] ?? $k), $v)) : '',
            'text'        => (string) $v,
            'switch'      => $v ? 'Yes' : '',
        };
        if ($txt !== '') {
            $parts[] = $f['label'] . ': ' . $txt;
        }
    }
    return implode(' · ', $parts);
}

function report_option_label(mixed $opt): string
{
    return is_array($opt) ? (string) ($opt['label'] ?? '') : (string) $opt;
}

/** Inclusive datetime bounds for a daterange value (open ends become far past/future). */
function report_range_bounds(array $range): array
{
    return [
        $range['from'] ? $range['from'] . ' 00:00:00' : '1000-01-01 00:00:00',
        $range['to'] ? $range['to'] . ' 23:59:59' : '9999-12-31 23:59:59',
    ];
}

/* ---------------------------------------------------------------------------
 * Running + rendering results
 * ------------------------------------------------------------------------- */

/** Execute a report and normalise its result. */
function report_run(array $def, array $filters): array
{
    $res = ($def['run'])($filters);
    $res = is_array($res) ? $res : [];
    $cols = [];
    foreach ($res['columns'] ?? [] as $key => $c) {
        $c = is_array($c) ? $c : ['label' => (string) $c];
        $c += ['label' => (string) $key, 'type' => 'text', 'class' => ''];
        if (!in_array($c['type'], REPORT_COLUMN_TYPES, true)) {
            $c['type'] = 'text';
        }
        $cols[(string) $key] = $c;
    }
    return [
        'columns' => $cols,
        'rows'    => array_values($res['rows'] ?? []),
        'totals'  => $res['totals'] ?? null,
        'chart'   => $res['chart'] ?? null,
        'summary' => $res['summary'] ?? [],
        'note'    => (string) ($res['note'] ?? ''),
    ];
}

/** Plain (unformatted) value of a cell – used for sorting and CSV. */
function report_raw(mixed $v): mixed
{
    if (is_array($v)) {
        return $v['label'] ?? ($v['text'] ?? ($v['value'] ?? ''));
    }
    return $v;
}

/**
 * HTML for one cell according to the column type.
 * badge: value 'Text' (colour from $row["<key>_color"]) or ['label' => .., 'color' => ..]
 * link:  value 'Text' (href from $row["<key>_url"]) or ['label' => .., 'url' => ..] – internal URLs only
 */
function report_cell(array $col, mixed $v, array $row = [], ?string $key = null): string
{
    if ($v === null || $v === '') {
        return '<span class="text-secondary">—</span>';
    }
    switch ($col['type']) {
        case 'money':
            return e(money($v));
        case 'number':
            $dec = (int) ($col['decimals'] ?? (is_numeric($v) && floor((float) $v) != (float) $v ? 1 : 0));
            return e(number_format((float) $v, $dec));
        case 'percent':
            $p = max(0, min(100, (float) $v));
            return '<div class="d-flex align-items-center gap-2"><span class="text-nowrap" style="min-width:3.5rem">' . e(number_format((float) $v, 1)) . '%</span>'
                . '<div class="progress progress-sm flex-fill" style="min-width:4rem"><div class="progress-bar" style="width:' . $p . '%;background:' . e(hex_color($col['color'] ?? null, module_color('reports'))) . '"></div></div></div>';
        case 'date':
            return e(fmt_date((string) $v));
        case 'datetime':
            return e(fmt_date((string) $v, true));
        case 'badge':
            $color = is_array($v) ? ($v['color'] ?? null) : ($key !== null ? ($row[$key . '_color'] ?? null) : null);
            return badge((string) report_raw($v), $color);
        case 'link':
            $href = (string) (is_array($v) ? ($v['url'] ?? '') : ($key !== null ? ($row[$key . '_url'] ?? '') : ''));
            $label = (string) report_raw($v);
            return $href !== '' && str_starts_with($href, '/') && !str_starts_with($href, '//') ? '<a href="' . e($href) . '">' . e($label) . '</a>' : e($label);
        default:
            return e(report_raw($v));
    }
}

/** Sort result rows by ?sort=<column>&dir=. Returns [rows, key, dir]. */
function report_sort(array $result): array
{
    $key = query('sort');
    $dir = query('dir') === 'desc' ? 'desc' : 'asc';
    if (!is_string($key) || !isset($result['columns'][$key])) {
        return [$result['rows'], null, $dir];
    }
    $rows = $result['rows'];
    usort($rows, function ($a, $b) use ($key, $dir) {
        $x = report_raw($a[$key] ?? null);
        $y = report_raw($b[$key] ?? null);
        $cmp = is_numeric($x) && is_numeric($y) ? ((float) $x <=> (float) $y) : strnatcasecmp((string) $x, (string) $y);
        return $dir === 'desc' ? -$cmp : $cmp;
    });
    return [$rows, $key, $dir];
}

function report_table(array $result): string
{
    $cols = $result['columns'];
    if (!$result['rows']) {
        return '<div class="card-body">' . empty_state('No results', 'Nothing matches these filters. Try widening the date range.', 'chart-dots-3') . '</div>';
    }
    [$rows, $sortKey, $dir] = report_sort($result);
    $numeric = fn ($c) => in_array($c['type'], ['money', 'number'], true);
    $html = '<div class="table-responsive"><table class="table table-vcenter card-table table-hover table-striped" id="report-table"><thead><tr>';
    foreach ($cols as $key => $c) {
        $active = $sortKey === $key;
        $next = $active && $dir === 'asc' ? 'desc' : 'asc';
        $html .= '<th class="' . ($numeric($c) ? 'text-end ' : '') . e($c['class']) . '"><a class="table-sort text-reset text-decoration-none' . ($active ? ' ' . $dir : '') . '" href="'
            . e(url_with(['sort' => $key, 'dir' => $next])) . '">' . e($c['label']) . '</a></th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach ($cols as $key => $c) {
            $html .= '<td class="' . ($numeric($c) ? 'text-end ' : '') . e($c['class']) . '">' . report_cell($c, $row[$key] ?? null, $row, $key) . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</tbody>';
    if (is_array($result['totals']) && $result['totals']) {
        $html .= '<tfoot><tr class="fw-bold">';
        $first = true;
        foreach ($cols as $key => $c) {
            $v = $result['totals'][$key] ?? null;
            $cell = $v === null ? ($first ? 'Total' : '') : report_cell($c, $v, $result['totals'], $key);
            $html .= '<td class="' . ($numeric($c) ? 'text-end' : '') . '">' . $cell . '</td>';
            $first = false;
        }
        $html .= '</tr></tfoot>';
    }
    return $html . '</table></div>';
}

/* ---------------------------------------------------------------------------
 * CSV export
 * ------------------------------------------------------------------------- */

/** Neutralise spreadsheet formula injection for text cells. */
function report_csv_safe(mixed $v): string
{
    $s = (string) $v;
    return preg_match('/^[\s]*[=+@-]|^[\t\r]/u', $s) ? "'" . $s : $s;
}

function report_csv_value(array $col, mixed $v): string
{
    if ($v === null || $v === '') {
        return '';
    }
    return match ($col['type']) {
        'money'    => number_format((float) $v, 2, '.', ''),
        'number'   => is_numeric($v) ? (string) (0 + $v) : report_csv_safe(report_raw($v)),
        'percent'  => number_format((float) $v, 1, '.', ''),
        'date'     => ($t = strtotime((string) $v)) ? date('Y-m-d', $t) : '',
        'datetime' => ($t = strtotime((string) $v)) ? date('Y-m-d H:i', $t) : '',
        default    => report_csv_safe(report_raw($v)),
    };
}

/** Stream the result as a CSV download (requires reports.export). */
function report_export_csv(array $def, array $result): never
{
    require_perm('reports.export');
    page(['layout' => false]);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    [$rows] = report_sort($result);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $def['slug'] . '-' . date('Y-m-d') . '.csv"');
    header('Cache-Control: no-store, max-age=0');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_map(fn ($c) => report_csv_safe($c['label']), array_values($result['columns'])), ',', '"', '');
    foreach ($rows as $row) {
        $line = [];
        foreach ($result['columns'] as $key => $c) {
            $line[] = report_csv_value($c, $row[$key] ?? null);
        }
        fputcsv($out, $line, ',', '"', '');
    }
    if (is_array($result['totals']) && $result['totals']) {
        $line = [];
        $first = true;
        foreach ($result['columns'] as $key => $c) {
            $v = $result['totals'][$key] ?? null;
            $line[] = $v === null ? ($first ? 'Total' : '') : report_csv_value($c, $v);
            $first = false;
        }
        fputcsv($out, $line, ',', '"', '');
    }
    fclose($out);
    exit;
}

/* ---------------------------------------------------------------------------
 * Recent runs (session) and favourites (per-user setting)
 * ------------------------------------------------------------------------- */

function report_recent_push(array $def, array $query, string $summary): void
{
    $list = array_values(array_filter($_SESSION['reports_recent'] ?? [], fn ($r) => is_array($r) && ($r['slug'] ?? '') !== $def['slug']));
    array_unshift($list, ['slug' => $def['slug'], 'query' => $query, 'summary' => mb_substr($summary, 0, 200), 'at' => date('Y-m-d H:i:s')]);
    $_SESSION['reports_recent'] = array_slice($list, 0, 8);
}

/** Recent runs for reports that still exist and are permitted. */
function report_recent(): array
{
    $out = [];
    foreach ($_SESSION['reports_recent'] ?? [] as $r) {
        $def = is_array($r) ? report_get((string) ($r['slug'] ?? '')) : null;
        if ($def && report_can_run($def)) {
            $out[] = $r + ['def' => $def];
        }
    }
    return $out;
}

function report_favourites(): array
{
    $raw = json_decode((string) setting('user.' . auth_id() . '.report_favourites', '[]'), true);
    return array_values(array_filter(is_array($raw) ? $raw : [], fn ($s) => is_string($s) && report_get($s)));
}

function report_toggle_favourite(string $slug): bool
{
    $favs = report_favourites();
    $on = !in_array($slug, $favs, true);
    $favs = $on ? array_merge($favs, [$slug]) : array_values(array_diff($favs, [$slug]));
    setting_set('user.' . auth_id() . '.report_favourites', json_encode(array_slice(array_values($favs), 0, 50)));
    return $on;
}

/** Coloured report card used on the overview + library. */
function report_card(array $def, bool $fav = false): string
{
    $c = $def['color'];
    return '<a href="' . e(report_url($def['slug'])) . '" class="card card-sm card-link card-link-pop text-reset text-decoration-none h-100">'
        . '<div class="card-status-start" style="background:' . e($c) . '"></div>'
        . '<div class="card-body"><div class="d-flex align-items-start">'
        . '<span class="avatar me-3 flex-shrink-0" style="background:' . e($c) . '1f;color:' . e($c) . '">' . icon($def['icon'], 'icon') . '</span>'
        . '<div class="flex-fill"><div class="fw-bold d-flex align-items-center">' . e($def['title'])
        . ($fav ? '<span class="ms-auto text-yellow" title="Favourite">' . icon('star-filled') . '</span>' : '') . '</div>'
        . '<div class="text-secondary small mt-1">' . e($def['description']) . '</div>'
        . '<div class="mt-2">' . badge($def['category'], report_category_meta($def['category'])['color']) . '</div>'
        . '</div></div></div></a>';
}

/* ---------------------------------------------------------------------------
 * Small helpers for definitions
 * ------------------------------------------------------------------------- */

function report_this_month(): array
{
    return ['from' => date('Y-m-01'), 'to' => date('Y-m-t')];
}

function report_this_year(): array
{
    return ['from' => date('Y-01-01'), 'to' => date('Y-12-31')];
}

/** Build an IN (...) placeholder list with uniquely named params (named params can't repeat). */
function report_in(string $prefix, array $values, array &$params): string
{
    $names = [];
    foreach (array_values($values) as $i => $v) {
        $params[$prefix . $i] = $v;
        $names[] = ':' . $prefix . $i;
    }
    return $names ? implode(',', $names) : 'NULL';
}

/** Apex chart options for a simple bar/donut/line chart. */
function report_chart(string $type, array $labels, array $series, array $extra = []): array
{
    $base = ['chart' => ['type' => $type, 'height' => 300]];
    if (in_array($type, ['donut', 'pie'], true)) {
        $base += ['labels' => array_values($labels), 'series' => array_values(array_map('floatval', $series)), 'legend' => ['position' => 'bottom'], 'dataLabels' => ['enabled' => true]];
    } else {
        $base += ['xaxis' => ['categories' => array_values($labels)], 'series' => $series];
    }
    return array_replace_recursive($base, $extra);
}
