<?php
/**
 * Application bootstrap – loaded by index.php (web) and tests/ (CLI).
 */
declare(strict_types=1);

if (!defined('APP_ROOT')) {
    define('APP_ROOT', dirname(__DIR__));
}
const APP_VERSION = '0.1.0';

require APP_ROOT . '/app/lib/DB.php';
require APP_ROOT . '/app/lib/helpers.php';
require APP_ROOT . '/app/lib/Auth.php';
require APP_ROOT . '/app/lib/Modules.php';
require APP_ROOT . '/app/lib/Router.php';
require APP_ROOT . '/app/lib/View.php';
require APP_ROOT . '/app/lib/Files.php';
require APP_ROOT . '/app/lib/Domain.php';

$configFile = APP_ROOT . '/app/config/config.php';
$GLOBALS['APP_CONFIG'] = is_file($configFile) ? require $configFile : [];
define('APP_INSTALLED', is_file($configFile) && is_file(APP_ROOT . '/storage/install.lock'));

// Errors: never show details to users in production, always log them.
error_reporting(E_ALL);
ini_set('display_errors', config('debug') ? '1' : '0');
ini_set('log_errors', '1');
if (is_dir(APP_ROOT . '/storage/logs') && is_writable(APP_ROOT . '/storage/logs')) {
    ini_set('error_log', APP_ROOT . '/storage/logs/php-error.log');
}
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
            echo '<!doctype html><title>Unavailable</title><p style="font-family:sans-serif;padding:2rem">The database is unavailable. Please try again shortly.</p>';
            exit;
        }
        throw $e;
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
