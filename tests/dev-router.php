<?php
/**
 * Router for PHP's built-in web server (local development only – cPanel uses .htaccess):
 *   php -S localhost:8000 -t . tests/dev-router.php
 */
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (str_starts_with($path, '/assets/') && !str_contains($path, '..') && is_file(dirname(__DIR__) . $path)) {
    return false;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';
require dirname(__DIR__) . '/index.php';
