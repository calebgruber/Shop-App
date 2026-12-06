<?php
/**
 * Entry point. Deliberately written in old-PHP-compatible syntax so that, on a
 * host running an unsupported PHP version or missing a required extension, we
 * can show a clear "how to fix" page instead of a blank HTTP 500.
 * The real front controller is app/front.php.
 */
define('APP_ROOT', __DIR__);
require_once APP_ROOT . '/app/lib/Development.php';

$rmsProblems = array();
if (PHP_VERSION_ID < 80100) {
    $rmsProblems[] = 'PHP 8.1 or newer is required, this server is running PHP ' . PHP_VERSION
        . '. In cPanel open "MultiPHP Manager" (or "Select PHP Version") and choose PHP 8.1, 8.2 or 8.3 for this domain.';
}
$rmsExtensions = array('pdo_mysql', 'mbstring', 'fileinfo', 'dom', 'openssl', 'json', 'ctype', 'session',
    'gd', 'iconv', 'libxml', 'simplexml', 'xml', 'xmlreader', 'xmlwriter', 'zip', 'zlib');
foreach ($rmsExtensions as $rmsExt) {
    if (!extension_loaded($rmsExt)) {
        $rmsProblems[] = 'The PHP extension "' . $rmsExt . '" is not enabled. In cPanel open "Select PHP Version" › Extensions'
            . ' (or ask your host to install ea-php-' . $rmsExt . ') and tick "' . $rmsExt . '".';
    }
}

if ($rmsProblems) {
    if (!headers_sent()) {
        header('HTTP/1.1 503 Service Unavailable', true, 503);
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
    }
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Server requirements not met</title>' . Development::fallbackStyles() . '</head>'
        . '<body class="' . Development::bodyClass() . '" style="font-family:system-ui,sans-serif;max-width:46rem;margin:3rem auto;padding:0 1rem;color:#1d273b">'
        . Development::banner()
        . '<h1 style="font-size:1.4rem">This server is not ready to run the app yet</h1>'
        . '<p>Please fix the following, then reload this page:</p><ul>';
    foreach ($rmsProblems as $rmsProblem) {
        echo '<li style="margin:.5rem 0">' . htmlspecialchars($rmsProblem, ENT_QUOTES, 'UTF-8') . '</li>';
    }
    echo '</ul></body></html>';
    exit;
}

require APP_ROOT . '/app/front.php';
