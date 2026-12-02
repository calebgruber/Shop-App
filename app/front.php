<?php
/**
 * Front controller – loaded by /index.php once the server passed the
 * requirements preflight. Every request (except static files in /assets) is
 * routed through here by .htaccess.
 */
declare(strict_types=1);

defined('APP_ROOT') || exit;
require APP_ROOT . '/app/bootstrap.php';

send_security_headers();

// Request path relative to the install folder
$uriPath = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$base = base_path();
if ($base !== '' && str_starts_with($uriPath, $base)) {
    $uriPath = substr($uriPath, strlen($base));
}
if (str_starts_with($uriPath, '/index.php')) {
    $uriPath = substr($uriPath, 10);
}

// Force HTTPS on real hosts
$host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
$isLocal = preg_match('/^(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$/', $host) === 1;
if (APP_INSTALLED && config('security.force_https', true) && !$isLocal && !is_https()) {
    header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 301);
    exit;
}

session_boot();

$route = Router::resolve($uriPath);
$GLOBALS['APP_ROUTE'] = $route;
$GLOBALS['APP_PAGE'] = ['layout' => 'app'];
$first = $route['parts'][0] ?? '';

// Not installed yet: only the installer is reachable
if (!APP_INSTALLED && $first !== 'install') {
    redirect('install');
}

try {
    if (is_post() && !csrf_valid()) {
        abort(419, 'Your form expired. Please go back, refresh the page and try again.');
    }

    $public = in_array($first, ['login', 'install', 'logo'], true);
    $user = APP_INSTALLED ? auth_user() : null;
    if (!$public && !$user) {
        if ($first === 'sort' || $first === 'live' || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            json_response(['error' => 'Not signed in'], 401);
        }
        $next = ($route['path'] ?? '') !== '' ? '/' . $route['path'] : '';
        redirect('login', $next ? ['next' => $next] : []);
    }

    $migrationsPending = $user && Migrate::pending();
    if ($migrationsPending && $first === 'live') {
        // Keep polling pages quiet (no reload loops) until an administrator runs the updates.
        session_write_close();
        json_response(['signed_in' => true, 'expires_in' => session_expires_in(), 'paused' => true]);
    }
    if ($migrationsPending && !$public && !in_array($route['path'] ?? '', ['admin/system', 'account', 'logout'], true)) {
        if (can('admin.settings')) {
            flash('warning', 'Database updates are pending. Back up your database, then run them from System.');
            redirect('admin/system');
        }
        abort(503, 'The application is being updated. Please ask an administrator to run database migrations.');
    }

    if ($user && !$migrationsPending && PHP_SAPI !== 'cli' && (int) setting('audit.last_pruned_at', 0) <= time() - 86400) {
        audit_prune();
    }

    if ($user && (int) $user['must_change_password'] === 1 && !in_array($first, ['account', 'logout', 'live'], true)) {
        flash('warning', 'Please set a new password before continuing.');
        redirect('account', ['tab' => 'security']);
    }

    if ($route['status'] !== 200 || !$route['file']) {
        abort(404);
    }

    if ($route['module']) {
        $m = module($route['module']);
        if (!$m || !$m['enabled']) {
            abort(404);
        }
        if (!can($m['permission'])) {
            abort(403, 'You do not have access to the ' . $m['label'] . ' module.');
        }
        foreach ($m['menu'] as $item) {
            if ($item['path'] !== '' && $item['path'] === $route['page'] && !empty($item['permission']) && !can($item['permission'])) {
                abort(403);
            }
        }
    }

    ob_start();
    (static function (string $__file, array $route) {
        $id = $route['id'];
        $ids = $route['ids'];
        require $__file;
    })($route['file'], $route);
    $content = (string) ob_get_clean();
} catch (HttpException $ex) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($ex->status);
    if (str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        json_response(['error' => $ex->getMessage() ?: 'Error'], $ex->status);
    }
    $GLOBALS['APP_PAGE'] = ['layout' => APP_INSTALLED && auth_user() ? 'app' : 'auth', 'title' => 'Error ' . $ex->status];
    ob_start();
    $status = $ex->status;
    $message = $ex->getMessage();
    require APP_ROOT . '/app/views/error.php';
    $content = (string) ob_get_clean();
} catch (Throwable $ex) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    error_log((string) $ex);
    http_response_code(500);
    $GLOBALS['APP_PAGE'] = ['layout' => APP_INSTALLED && auth_user() ? 'app' : 'auth', 'title' => 'Something went wrong'];
    ob_start();
    $status = 500;
    $message = config('debug') ? $ex->getMessage() . ' in ' . $ex->getFile() . ':' . $ex->getLine() : 'An unexpected error occurred. It has been logged.';
    require APP_ROOT . '/app/views/error.php';
    $content = (string) ob_get_clean();
}

$layout = $GLOBALS['APP_PAGE']['layout'] ?? 'app';
if ($layout === false) {
    echo $content;
    exit;
}
require APP_ROOT . '/app/views/' . ($layout === 'auth' ? 'auth' : 'layout') . '.php';
