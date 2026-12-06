<?php
/**
 * Application bootstrap – loaded by app/front.php (web) and tests/ (CLI).
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}
const APP_VERSION = '0.1.0';
require_once APP_ROOT . '/app/lib/Development.php';

// Log (never display) errors from the very first line, so boot failures end up
// in storage/logs/php-error.log (or the host's error_log) instead of a blank 500.
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
if (is_dir(APP_ROOT . '/storage/logs') && is_writable(APP_ROOT . '/storage/logs')) {
    ini_set('error_log', APP_ROOT . '/storage/logs/php-error.log');
}

if (PHP_SAPI !== 'cli') {
    register_shutdown_function(static function (): void {
        $err = error_get_last();
        if (!$err || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            return;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        // Details are only shown before installation (nothing to protect yet) or in debug mode.
        $installed = is_file(APP_ROOT . '/app/config/config.php') && is_file(APP_ROOT . '/storage/install.lock');
        $details = !$installed || !empty($GLOBALS['APP_CONFIG']['debug']);
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: no-store');
        }
        $log = (string) ini_get('error_log');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Something went wrong</title>'
            . Development::fallbackStyles() . '</head>'
            . '<body class="' . Development::bodyClass() . '" style="font-family:system-ui,sans-serif;max-width:46rem;margin:3rem auto;padding:0 1rem;color:#1d273b">'
            . Development::banner()
            . '<h1 style="font-size:1.4rem">Something went wrong</h1>'
            . '<p>The application hit a fatal error and could not finish loading. It has been written to the PHP error log'
            . ($details && $log !== '' ? ' (<code>' . htmlspecialchars($log, ENT_QUOTES, 'UTF-8') . '</code>)' : '') . '.</p>';
        if ($details) {
            echo '<pre style="white-space:pre-wrap;background:#f6f8fb;padding:1rem;border-radius:4px">'
                . htmlspecialchars($err['message'] . "\n" . $err['file'] . ':' . $err['line'], ENT_QUOTES, 'UTF-8') . '</pre>';
        }
        echo '</body></html>';
    });
}

require APP_ROOT . '/app/lib/DB.php';
require APP_ROOT . '/app/lib/helpers.php';
require APP_ROOT . '/app/lib/ProductionContact.php';
require APP_ROOT . '/app/lib/Auth.php';
require APP_ROOT . '/app/lib/Modules.php';
require APP_ROOT . '/app/lib/Router.php';
require APP_ROOT . '/app/lib/Live.php';
require APP_ROOT . '/app/lib/View.php';
require APP_ROOT . '/app/lib/Files.php';
require APP_ROOT . '/app/lib/Domain.php';
require APP_ROOT . '/app/lib/Migrate.php';
require APP_ROOT . '/app/lib/WebAuthn.php';

$configFile = APP_ROOT . '/app/config/config.php';
$GLOBALS['APP_CONFIG'] = is_file($configFile) ? require $configFile : [];
define('APP_INSTALLED', is_file($configFile) && is_file(APP_ROOT . '/storage/install.lock'));

// Errors: never show details to users in production, always log them.
ini_set('display_errors', config('debug') ? '1' : '0');
mb_internal_encoding('UTF-8');

if (is_file($configFile) && !empty($GLOBALS['APP_CONFIG']['db'])) {
    try {
        DB::init($GLOBALS['APP_CONFIG']['db']);
        $tz = (string) setting('business.timezone', 'UTC');
        if (in_array($tz, timezone_identifiers_list(), true)) {
            date_default_timezone_set($tz);
            $offset = (new DateTime('now', new DateTimeZone($tz)))->format('P');
            DB::pdo()->exec("SET time_zone = '" . $offset . "'");
        }
    } catch (Throwable $e) {
        error_log('DB connection failed: ' . $e->getMessage());
        if (PHP_SAPI !== 'cli') {
            http_response_code(503);
            echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Unavailable</title>'
                . Development::fallbackStyles() . '</head><body class="' . Development::bodyClass() . '">'
                . Development::banner()
                . '<p style="font-family:sans-serif;padding:2rem">The database is unavailable. Please try again shortly.</p></body></html>';
            exit;
        }
        throw $e;
    }
    // A failed upgrade must not prevent an administrator opening System to retry.
    if (APP_INSTALLED && (string) setting('system.auto_migrate', '1') === '1') {
        try {
            Migrate::run();
        } catch (Throwable $e) {
            error_log('Database migration failed: ' . $e->getMessage());
            $GLOBALS['APP_MIGRATION_FAILED'] = true;
        }
    }
}

function csp_nonce(): string
{
    static $nonce = null;
    return $nonce ??= base64_encode(random_bytes(16));
}

function send_security_headers(): void
{
    $cdn = rtrim((string) config('tabler.cdn', 'https://cdn.jsdelivr.net/npm'), '/');
    $cdnHost = preg_replace('#^(https?://[^/]+).*$#', '$1', $cdn);
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    header(
        "Content-Security-Policy: default-src 'self'; "
        . "script-src 'self' 'nonce-" . csp_nonce() . "' $cdnHost; "
        . "style-src 'self' 'unsafe-inline' $cdnHost; "
        . "font-src 'self' data: $cdnHost; "
        . "img-src 'self' data: blob: https:; "
        . "connect-src 'self' $cdnHost; "
        . "frame-src 'self'; "
        . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'"
    );
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
    }
}
