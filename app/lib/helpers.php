<?php
defined('APP_ROOT') || exit;

/* ==========================================================================
 * Configuration & settings
 * ======================================================================== */

function config(string $key, mixed $default = null): mixed
{
    $value = $GLOBALS['APP_CONFIG'] ?? [];
    foreach (explode('.', $key) as $part) {
        if (!is_array($value) || !array_key_exists($part, $value)) {
            return $default;
        }
        $value = $value[$part];
    }
    return $value;
}

/** Runtime settings stored in the `settings` table (cached per request). */
function setting(string $key, mixed $default = null): mixed
{
    static $cache = null;
    if ($key === '__flush__') {
        $cache = null;
        return null;
    }
    if ($cache === null) {
        try {
            $cache = DB::pairs('SELECT `key`, `value` FROM settings');
        } catch (Throwable) {
            $cache = [];
        }
    }
    return array_key_exists($key, $cache) && $cache[$key] !== null && $cache[$key] !== '' ? $cache[$key] : $default;
}

function setting_set(string $key, ?string $value): void
{
    DB::run(
        'INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
        ['k' => $key, 'v' => $value]
    );
    setting('__flush__');
}

/* ==========================================================================
 * URLs, redirects & responses
 * ======================================================================== */

function base_path(): string
{
    static $base = null;
    if ($base === null) {
        $configured = rtrim((string) config('base_url', ''), '/');
        if ($configured !== '') {
            $base = rtrim((string) parse_url($configured, PHP_URL_PATH), '/');
        } else {
            $dir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
            $base = rtrim($dir, '/.');
        }
    }
    return $base;
}

function url(string $path = '', array $query = []): string
{
    $u = base_path() . '/' . ltrim($path, '/');
    if ($query) {
        $u .= '?' . http_build_query($query);
    }
    return $u;
}

/** Same page, with query parameters merged in (used for sorting/paging links). */
function url_with(array $merge): string
{
    $q = array_merge($_GET, $merge);
    unset($q['_route']);
    $q = array_filter($q, fn ($v) => $v !== null && $v !== '');
    return url(current_route(), $q);
}

function current_route(): string
{
    return $GLOBALS['APP_ROUTE']['path'] ?? '';
}

function asset(string $path): string
{
    $file = APP_ROOT . '/assets/' . ltrim($path, '/');
    $v = is_file($file) ? filemtime($file) : '1';
    return url('assets/' . ltrim($path, '/')) . '?v=' . $v;
}

/** Tabler core / bundled library URL – local copy if present, CDN otherwise. */
function tabler_url(string $distPath): string
{
    if (tabler_is_local()) {
        return url('assets/tabler/dist/' . ltrim($distPath, '/'));
    }
    return rtrim((string) config('tabler.cdn', 'https://cdn.jsdelivr.net/npm'), '/')
        . '/@tabler/core@' . config('tabler.version', '1.7.5') . '/dist/' . ltrim($distPath, '/');
}

function tabler_icons_url(): string
{
    if (is_file(APP_ROOT . '/assets/tabler-icons/tabler-icons.min.css')) {
        return url('assets/tabler-icons/tabler-icons.min.css');
    }
    return rtrim((string) config('tabler.cdn', 'https://cdn.jsdelivr.net/npm'), '/')
        . '/@tabler/icons-webfont@' . config('tabler.icons_version', '3.53.0') . '/dist/tabler-icons.min.css';
}

function tabler_is_local(): bool
{
    $src = config('tabler.source', 'auto');
    if ($src === 'local') {
        return true;
    }
    if ($src === 'cdn') {
        return false;
    }
    return is_file(APP_ROOT . '/assets/tabler/dist/css/tabler.min.css');
}

function redirect(string $path, array $query = []): never
{
    $target = preg_match('#^https?://#i', $path) ? $path : url($path, $query);
    header('Location: ' . $target, true, 303);
    exit;
}

/** Redirect back to the referring page when it is on this site, otherwise to $fallback. */
function back(string $fallback = ''): never
{
    $ref = $_SERVER['HTTP_REFERER'] ?? '';
    $host = $_SERVER['HTTP_HOST'] ?? '';
    $refHost = (string) parse_url($ref, PHP_URL_HOST);
    $refPort = parse_url($ref, PHP_URL_PORT);
    if ($ref !== '' && strcasecmp($refHost . ($refPort ? ':' . $refPort : ''), $host) === 0) {
        header('Location: ' . $ref, true, 303);
        exit;
    }
    redirect($fallback);
}

function json_response(mixed $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    exit;
}

function abort(int $code = 404, string $message = ''): never
{
    throw new HttpException($code, $message);
}

final class HttpException extends RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message, $status);
    }
}

/* ==========================================================================
 * Escaping & small HTML helpers
 * ======================================================================== */

function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Render an attribute array. true => bare attribute, false/null => omitted. */
function attrs(array $attrs): string
{
    $out = '';
    foreach ($attrs as $k => $v) {
        if ($v === false || $v === null) {
            continue;
        }
        if (!preg_match('/^[a-zA-Z_:][a-zA-Z0-9_:.-]*$/', (string) $k)) {
            continue;
        }
        $out .= $v === true ? ' ' . $k : ' ' . $k . '="' . e($v) . '"';
    }
    return $out;
}

function icon(string $name, string $class = ''): string
{
    $name = preg_replace('/[^a-z0-9-]/', '', strtolower($name)) ?: 'point';
    return '<i class="ti ti-' . $name . ($class ? ' ' . e($class) : '') . '" aria-hidden="true"></i>';
}

/** Validate a #rrggbb colour, returning $fallback when invalid. */
function hex_color(?string $c, string $fallback = '#066fd1'): string
{
    return is_string($c) && preg_match('/^#[0-9a-fA-F]{6}$/', $c) ? strtolower($c) : $fallback;
}

function hex_rgb(string $hex): string
{
    $hex = ltrim(hex_color($hex), '#');
    return implode(', ', array_map('hexdec', str_split($hex, 2)));
}

/** Black or white text for best contrast on $hex. */
function contrast_color(string $hex): string
{
    [$r, $g, $b] = array_map('hexdec', str_split(ltrim(hex_color($hex), '#'), 2));
    return (0.299 * $r + 0.587 * $g + 0.114 * $b) > 160 ? '#1d273b' : '#ffffff';
}

/** A Tabler badge in any hex colour. $light = Tabler "-lt" style. */
function badge(?string $text, ?string $color = null, bool $light = true): string
{
    $c = hex_color($color, '#868e96');
    $style = $light
        ? "background-color: {$c}22; color: {$c};"
        : "background-color: {$c}; color: " . contrast_color($c) . ';';
    return '<span class="badge" style="' . $style . '">' . e($text) . '</span>';
}

function status_dot(?string $color, bool $animated = false): string
{
    $c = hex_color($color, '#868e96');
    return '<span class="status-dot' . ($animated ? ' status-dot-animated' : '') . '" style="--tblr-status-color:' . $c . ';background-color:' . $c . '"></span>';
}

function avatar(?array $user, string $size = 'sm'): string
{
    $name = trim(($user['first_name'] ?? '?') . ' ' . ($user['last_name'] ?? ''));
    $c = hex_color($user['color'] ?? null, '#066fd1');
    return '<span class="avatar avatar-' . e($size) . ' rounded" style="background-color:' . $c . '22;color:' . $c . '" title="' . e($name) . '">' . e(initials($name)) . '</span>';
}

function initials(string $name): string
{
    $parts = preg_split('/\s+/', trim($name)) ?: [];
    $i = '';
    foreach (array_slice($parts, 0, 2) as $p) {
        $i .= mb_strtoupper(mb_substr($p, 0, 1));
    }
    return $i ?: '?';
}

function full_name(?array $u): string
{
    if (!$u) {
        return '';
    }
    return trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
}

/* ==========================================================================
 * Formatting
 * ======================================================================== */

function money(mixed $amount): string
{
    return setting('business.currency_symbol', '£') . number_format((float) $amount, 2);
}

function fmt_date(?string $dt, bool $time = false): string
{
    if (!$dt) {
        return '—';
    }
    $ts = strtotime($dt);
    if ($ts === false) {
        return '—';
    }
    $fmt = (string) setting('business.date_format', 'd M Y');
    return date($time ? $fmt . ' H:i' : $fmt, $ts);
}

function time_ago(?string $dt): string
{
    if (!$dt) {
        return '—';
    }
    $diff = time() - strtotime($dt);
    $future = $diff < 0;
    $diff = abs($diff);
    $units = [31536000 => 'year', 2592000 => 'month', 604800 => 'week', 86400 => 'day', 3600 => 'hour', 60 => 'minute'];
    foreach ($units as $secs => $label) {
        if ($diff >= $secs) {
            $n = intdiv($diff, $secs);
            $s = $n . ' ' . $label . ($n > 1 ? 's' : '');
            return $future ? 'in ' . $s : $s . ' ago';
        }
    }
    return 'just now';
}

function truncate(?string $s, int $len = 80): string
{
    $s = (string) $s;
    return mb_strlen($s) > $len ? mb_substr($s, 0, $len - 1) . '…' : $s;
}

/* ==========================================================================
 * Request input – always validated / typed
 * ======================================================================== */

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function input(string $key, mixed $default = null): mixed
{
    return $_POST[$key] ?? $default;
}

function query(string $key, mixed $default = null): mixed
{
    $v = $_GET[$key] ?? $default;
    return is_array($v) ? $default : $v;
}

/** Trimmed single-line string from POST, length limited, control chars stripped. */
function str_in(string $key, int $max = 255, string $source = 'post'): string
{
    $v = $source === 'get' ? ($_GET[$key] ?? '') : ($_POST[$key] ?? '');
    if (!is_string($v)) {
        return '';
    }
    $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '');
    return mb_substr($v, 0, $max);
}

/** Multi-line text from POST (keeps newlines). */
function text_in(string $key, int $max = 65000): string
{
    $v = $_POST[$key] ?? '';
    if (!is_string($v)) {
        return '';
    }
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    return mb_substr(trim($v), 0, $max);
}

function int_in(string $key, ?int $default = null, string $source = 'post'): ?int
{
    $v = $source === 'get' ? ($_GET[$key] ?? null) : ($_POST[$key] ?? null);
    if (is_int($v)) {
        return $v;
    }
    if (!is_string($v) || !preg_match('/^-?\d{1,10}$/', trim($v))) {
        return $default;
    }
    return (int) $v;
}

/** Positive id or null (empty select). */
function id_in(string $key, string $source = 'post'): ?int
{
    $v = int_in($key, null, $source);
    return $v !== null && $v > 0 ? $v : null;
}

/** Array of positive ints from a multi-select. */
function ids_in(string $key): array
{
    $v = $_POST[$key] ?? [];
    if (!is_array($v)) {
        return [];
    }
    $out = [];
    foreach ($v as $item) {
        if (is_string($item) && ctype_digit($item) && (int) $item > 0) {
            $out[] = (int) $item;
        }
    }
    return array_values(array_unique($out));
}

function dec_in(string $key, ?float $default = 0.0): ?float
{
    $v = $_POST[$key] ?? null;
    if (!is_string($v) || trim($v) === '') {
        return $default;
    }
    $v = str_replace([',', ' '], '', $v);
    return is_numeric($v) ? round((float) $v, 3) : $default;
}

function bool_in(string $key): int
{
    $v = $_POST[$key] ?? null;
    return in_array($v, ['1', 'on', 'true', 'yes'], true) ? 1 : 0;
}

function color_in(string $key, string $default = '#066fd1'): string
{
    return hex_color(is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : null, $default);
}

/** Y-m-d from POST, or null. */
function date_in(string $key): ?string
{
    $v = $_POST[$key] ?? '';
    if (!is_string($v) || $v === '') {
        return null;
    }
    $d = DateTime::createFromFormat('!Y-m-d', trim($v));
    return $d && $d->format('Y-m-d') === trim($v) ? $d->format('Y-m-d') : null;
}

/** Combines name[date] + name[time] (see form_datetime) into Y-m-d H:i:s. */
function datetime_in(string $key): ?string
{
    $v = $_POST[$key] ?? null;
    if (is_string($v)) {
        $v = ['date' => substr($v, 0, 10), 'time' => substr($v, 11, 5)];
    }
    if (!is_array($v) || !is_string($v['date'] ?? null) || $v['date'] === '') {
        return null;
    }
    $time = is_string($v['time'] ?? null) && preg_match('/^\d{2}:\d{2}$/', $v['time']) ? $v['time'] : '00:00';
    $d = DateTime::createFromFormat('!Y-m-d H:i', $v['date'] . ' ' . $time);
    return $d ? $d->format('Y-m-d H:i:s') : null;
}

function email_in(string $key): string
{
    $v = mb_strtolower(str_in($key, 190));
    return filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : '';
}

function url_in(string $key): string
{
    $v = str_in($key, 255);
    if ($v === '') {
        return '';
    }
    if (!preg_match('#^https?://#i', $v)) {
        $v = 'https://' . $v;
    }
    return filter_var($v, FILTER_VALIDATE_URL) ? $v : '';
}

/** One of an allow-list of values. */
function enum_in(string $key, array $allowed, ?string $default = null, string $source = 'post'): ?string
{
    $v = $source === 'get' ? ($_GET[$key] ?? null) : ($_POST[$key] ?? null);
    return is_string($v) && in_array($v, $allowed, true) ? $v : $default;
}

/** Icon name (Tabler Icons slug). */
function icon_in(string $key, string $default = 'point'): string
{
    $v = str_in($key, 60);
    $v = preg_replace('/^ti-/', '', strtolower($v));
    return preg_match('/^[a-z0-9-]{1,60}$/', $v) ? $v : $default;
}

/* ==========================================================================
 * Session, flash messages, old input & validation errors
 * ======================================================================== */

function flash(string $type, string $message): void
{
    $_SESSION['_flash'][] = ['type' => $type, 'message' => $message];
}

function flashes(): array
{
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $f;
}

/** Store errors + submitted input for the next request and redirect back. */
function fail_back(array $errors, string $fallback = ''): never
{
    $old = $_POST;
    unset($old['_csrf']);
    foreach (array_keys($old) as $k) {
        if (str_contains((string) $k, 'pass')) {
            unset($old[$k]);
        }
    }
    $_SESSION['_old'] = $old;
    $_SESSION['_errors'] = $errors;
    flash('danger', 'Please correct the highlighted fields.');
    back($fallback !== '' ? $fallback : current_route());
}

function old(string $key, mixed $default = null): mixed
{
    static $old = null;
    if ($old === null) {
        $old = $_SESSION['_old'] ?? [];
        unset($_SESSION['_old']);
    }
    return $old[$key] ?? $default;
}

function errors(): array
{
    static $errors = null;
    if ($errors === null) {
        $errors = $_SESSION['_errors'] ?? [];
        unset($_SESSION['_errors']);
    }
    return $errors;
}

function error_for(string $key): ?string
{
    return errors()[$key] ?? null;
}

/* ==========================================================================
 * CSRF
 * ======================================================================== */

function csrf_token(): string
{
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_valid(): bool
{
    $sent = $_POST['_csrf'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($sent) && !empty($_SESSION['_csrf']) && hash_equals($_SESSION['_csrf'], $sent);
}

/* ==========================================================================
 * Audit log
 * ======================================================================== */

function audit(string $action, ?string $entityType = null, ?int $entityId = null, mixed $details = null): void
{
    try {
        DB::insert('audit_log', [
            'user_id'     => auth_id(),
            'action'      => mb_substr($action, 0, 60),
            'entity_type' => $entityType,
            'entity_id'   => $entityId,
            'details'     => $details === null ? null : (is_string($details) ? $details : json_encode($details, JSON_UNESCAPED_UNICODE)),
            'ip'          => client_ip(),
        ]);
    } catch (Throwable $e) {
        error_log('Audit failed: ' . $e->getMessage());
    }
}

/** Days of audit history kept (setting audit.retention_days, 1..3650, default 7). */
function audit_retention_days(): int
{
    $days = (int) setting('audit.retention_days', 7);
    return $days >= 1 && $days <= 3650 ? $days : 7;
}

/**
 * Delete audit_log rows older than the retention period, at most once per 24 hours
 * (unless $force). Returns the number of rows deleted; never throws.
 */
function audit_prune(bool $force = false, ?int $now = null): int
{
    $now ??= time();
    try {
        $last = (string) setting('audit.last_pruned_at', '');
        if (!$force && $last !== '' && ctype_digit($last) && $now - (int) $last < 86400) {
            return 0;
        }
        // Atomically claim this run so concurrent requests do not prune twice.
        $stamp = (string) $now;
        $row = DB::one('SELECT `value` FROM settings WHERE `key` = ?', ['audit.last_pruned_at']);
        if ($row === null) {
            try {
                DB::run('INSERT INTO settings (`key`, `value`) VALUES (?, ?)', ['audit.last_pruned_at', $stamp]);
            } catch (Throwable) {
                if (!$force) {
                    return 0;
                }
            }
        } else {
            $old = (string) ($row['value'] ?? '');
            if (!$force && ctype_digit($old) && $now - (int) $old < 86400) {
                return 0;
            }
            $claimed = $row['value'] === null
                ? DB::run('UPDATE settings SET `value` = ? WHERE `key` = ? AND `value` IS NULL', [$stamp, 'audit.last_pruned_at'])->rowCount()
                : DB::run('UPDATE settings SET `value` = ? WHERE `key` = ? AND `value` = ?', [$stamp, 'audit.last_pruned_at', $old])->rowCount();
            if (!$force && $claimed !== 1) {
                return 0;
            }
        }
        setting('__flush__');

        $cutoff = date('Y-m-d H:i:s', $now - audit_retention_days() * 86400);
        $sql = DB::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'DELETE FROM audit_log WHERE created_at < ? ORDER BY id LIMIT 5000'
            : 'DELETE FROM audit_log WHERE id IN (SELECT id FROM audit_log WHERE created_at < ? ORDER BY id LIMIT 5000)';
        $deleted = 0;
        for ($i = 0; $i < 40; $i++) {
            $n = DB::run($sql, [$cutoff])->rowCount();
            $deleted += $n;
            if ($n < 5000) {
                break;
            }
        }
        return $deleted;
    } catch (Throwable $e) {
        error_log('Audit prune failed: ' . $e->getMessage());
        return 0;
    }
}

function client_ip(): string
{
    return substr((string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), 0, 45);
}

/* ==========================================================================
 * Lists: whitelisted sorting, search & pagination
 * ======================================================================== */

/**
 * Build an ORDER BY from ?sort=&dir= using a whitelist of key => SQL column.
 * Returns [sql, sortKey, dir].
 */
function sort_sql(array $allowed, string $defaultKey, string $defaultDir = 'asc'): array
{
    $key = query('sort', $defaultKey);
    if (!is_string($key) || !array_key_exists($key, $allowed)) {
        $key = $defaultKey;
    }
    $dir = strtolower((string) query('dir', $defaultDir)) === 'desc' ? 'desc' : 'asc';
    return ['ORDER BY ' . $allowed[$key] . ' ' . strtoupper($dir), $key, $dir];
}

/** Tabler "table-sort" header button that toggles server-side sorting. */
function sort_th(string $label, string $key, array $sort, string $class = ''): string
{
    [, $current, $dir] = $sort;
    $active = $current === $key;
    $next = $active && $dir === 'asc' ? 'desc' : 'asc';
    $cls = 'table-sort' . ($active ? ' ' . $dir : '');
    return '<th class="' . e($class) . '"><a href="' . e(url_with(['sort' => $key, 'dir' => $next, 'page' => null])) . '" class="' . $cls . ' text-reset text-decoration-none">' . e($label) . '</a></th>';
}

/**
 * Run a paginated query. $sql must not contain LIMIT.
 * Returns ['rows' => [], 'total' => int, 'page' => int, 'pages' => int, 'per_page' => int].
 */
function paginate(string $countSql, string $sql, array $params = [], int $perPage = 25): array
{
    $perPage = max(5, min(200, (int) query('per_page', $perPage)));
    $total = (int) DB::value($countSql, $params);
    $pages = max(1, (int) ceil($total / $perPage));
    $page = max(1, min($pages, (int) query('page', 1)));
    $offset = ($page - 1) * $perPage;
    $rows = DB::all($sql . ' LIMIT ' . (int) $perPage . ' OFFSET ' . (int) $offset, $params);
    return compact('rows', 'total', 'page', 'pages') + ['per_page' => $perPage];
}

function pagination(array $p): string
{
    if ($p['total'] === 0) {
        return '';
    }
    $from = ($p['page'] - 1) * $p['per_page'] + 1;
    $to = min($p['total'], $p['page'] * $p['per_page']);
    $html = '<div class="card-footer d-flex align-items-center">';
    $html .= '<p class="m-0 text-secondary">Showing <span>' . $from . '</span> to <span>' . $to . '</span> of <span>' . $p['total'] . '</span> entries</p>';
    $html .= '<ul class="pagination m-0 ms-auto">';
    $prev = $p['page'] > 1;
    $html .= '<li class="page-item' . ($prev ? '' : ' disabled') . '"><a class="page-link" href="' . ($prev ? e(url_with(['page' => $p['page'] - 1])) : '#') . '">' . icon('chevron-left') . ' prev</a></li>';
    $start = max(1, $p['page'] - 2);
    $end = min($p['pages'], $p['page'] + 2);
    for ($i = $start; $i <= $end; $i++) {
        $html .= '<li class="page-item' . ($i === $p['page'] ? ' active' : '') . '"><a class="page-link" href="' . e(url_with(['page' => $i])) . '">' . $i . '</a></li>';
    }
    $next = $p['page'] < $p['pages'];
    $html .= '<li class="page-item' . ($next ? '' : ' disabled') . '"><a class="page-link" href="' . ($next ? e(url_with(['page' => $p['page'] + 1])) : '#') . '">next ' . icon('chevron-right') . '</a></li>';
    $html .= '</ul></div>';
    return $html;
}

/* ==========================================================================
 * HTML sanitising for rich-text (wiki, notes)
 * ======================================================================== */

/**
 * Allow-list HTML sanitiser (no external dependency). Strips scripts, event
 * handlers, styles with expressions and javascript: URLs.
 */
function clean_html(?string $html): string
{
    $html = (string) $html;
    if (trim($html) === '') {
        return '';
    }
    $allowed = [
        'p' => [], 'br' => [], 'b' => [], 'strong' => [], 'i' => [], 'em' => [], 'u' => [], 's' => [], 'sub' => [], 'sup' => [],
        'h1' => [], 'h2' => [], 'h3' => [], 'h4' => [], 'h5' => [], 'h6' => [], 'blockquote' => [], 'pre' => [], 'code' => [],
        'ul' => [], 'ol' => [], 'li' => [], 'hr' => [], 'span' => [], 'div' => [],
        'a' => ['href', 'title', 'target'], 'img' => ['src', 'alt', 'width', 'height'],
        'table' => [], 'thead' => [], 'tbody' => [], 'tfoot' => [], 'tr' => [], 'th' => ['colspan', 'rowspan'], 'td' => ['colspan', 'rowspan'],
    ];
    $doc = new DOMDocument();
    $prev = libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="utf-8"?><div id="__root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $root = $doc->getElementById('__root');
    if (!$root) {
        return e(strip_tags($html));
    }
    $walk = function (DOMNode $node) use (&$walk, $allowed, $doc) {
        for ($i = $node->childNodes->length - 1; $i >= 0; $i--) {
            $child = $node->childNodes->item($i);
            if ($child instanceof DOMElement) {
                $tag = strtolower($child->tagName);
                if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button', 'textarea', 'select', 'link', 'meta', 'svg', 'math'], true)) {
                    $node->removeChild($child);
                    continue;
                }
                if (!array_key_exists($tag, $allowed)) {
                    $walk($child);
                    while ($child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                    continue;
                }
                foreach (iterator_to_array($child->attributes) as $attr) {
                    $name = strtolower($attr->name);
                    if (!in_array($name, $allowed[$tag], true)) {
                        $child->removeAttribute($attr->name);
                        continue;
                    }
                    if (in_array($name, ['href', 'src'], true)) {
                        $val = trim($attr->value);
                        $ok = preg_match('#^(https?://|mailto:|/(?![/\\\\])|\#)#i', $val) || ($name === 'src' && preg_match('#^data:image/(png|jpe?g|gif|webp);base64,#i', $val));
                        if (!$ok) {
                            $child->removeAttribute($attr->name);
                        }
                    }
                }
                if ($tag === 'a') {
                    $child->setAttribute('rel', 'noopener noreferrer');
                    if ($child->hasAttribute('target')) {
                        $child->setAttribute('target', '_blank');
                    }
                }
                $walk($child);
            } elseif ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) {
                $node->removeChild($child);
            }
        }
    };
    $walk($root);
    $out = '';
    foreach ($root->childNodes as $c) {
        $out .= $doc->saveHTML($c);
    }
    return $out;
}

/** Plain text with line breaks preserved – for notes / descriptions. */
function nl2br_e(?string $s): string
{
    return nl2br(e($s), false);
}
