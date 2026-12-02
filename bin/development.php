<?php
// Reject direct web execution before loading any application code.
if (PHP_SAPI !== 'cli') {
    header('HTTP/1.1 404 Not Found', true, 404);
    exit;
}

define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/app/lib/Development.php';

$command = isset($argv[1]) ? $argv[1] : 'status';
if ($argc > 2 || !in_array($command, array('status', 'on', 'off'), true)) {
    fwrite(STDERR, "Usage: php bin/development.php [status|on|off]\n");
    exit(2);
}
try {
    if ($command !== 'status') {
        Development::setEnabled($command === 'on');
    }
    fwrite(STDOUT, 'Development mode: ' . (Development::enabled() ? 'on' : 'off') . "\n");
} catch (Exception $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
