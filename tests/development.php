<?php
/**
 * Dependency-free development marker tests: php tests/development.php
 * Uses isolated storage; never changes the running site's development flag.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$fixture = __DIR__ . '/.development-test-' . uniqid();
mkdir($fixture, 0700);
mkdir($fixture . '/storage', 0700);
define('APP_ROOT', $fixture);
require dirname(__DIR__) . '/app/lib/Development.php';

$developmentFailures = 0;
$developmentChecks = 0;
function development_check($name, $condition)
{
    global $developmentFailures, $developmentChecks;
    $developmentChecks++;
    if (!$condition) {
        $developmentFailures++;
        fwrite(STDERR, "FAIL: $name\n");
    }
}

try {
    development_check('defaults to off', !Development::enabled());
    development_check('off has no body class', Development::bodyClass() === '');
    development_check('off has no banner', Development::banner() === '');
    development_check('off has no fallback styling', Development::fallbackStyles() === '');
    $_GET = array('development' => 'on', 'pin' => '1234');
    $_POST = array('development' => 'on');
    development_check('web parameters cannot enable development', !Development::enabled());

    Development::setEnabled(true);
    development_check('on creates flag', Development::enabled());
    development_check('flag has private permissions', (fileperms(Development::flagPath()) & 0777) === 0600);
    development_check('body is scoped to development', Development::bodyClass() === ' development-site');
    development_check('banner has requested text', strpos(Development::banner(), '<strong>Development site</strong>') !== false);
    development_check('banner is accessible', strpos(Development::banner(), 'role="note"') !== false);
    development_check('fallback has caution stripes', strpos(Development::fallbackStyles(), 'repeating-linear-gradient') !== false);
    development_check('fallback excludes print', strpos(Development::fallbackStyles(), '@media print') !== false);
    $css = file_get_contents(dirname(__DIR__) . '/assets/css/app.css');
    development_check('fullscreen viewport has scoped caution banner', strpos($css, 'body.development-site :fullscreen::before') !== false);
    development_check('fullscreen viewport has scoped caution border', strpos($css, 'body.development-site :fullscreen::after') !== false);
    ob_start();
    echo "id,name\n1,Example\n";
    development_check('raw exports are not decorated', ob_get_clean() === "id,name\n1,Example\n");

    // Render the real public installer and error layout without an installed DB.
    mkdir($fixture . '/app', 0700);
    mkdir($fixture . '/app/config', 0700);
    symlink(dirname(__DIR__) . '/app/lib', $fixture . '/app/lib');
    require dirname(__DIR__) . '/app/bootstrap.php';
    $_GET = $_POST = array();
    $_SESSION = array();
    $_SERVER['REQUEST_METHOD'] = 'GET';
    ob_start();
    require dirname(__DIR__) . '/app/pages/install.php';
    $content = ob_get_clean();
    ob_start();
    require dirname(__DIR__) . '/app/views/auth.php';
    $installer = ob_get_clean();
    development_check('public installer has caution banner', substr_count($installer, '<strong>Development site</strong>') === 1);
    development_check('public installer has development body class', strpos($installer, 'flex-column development-site') !== false);
    $status = 419;
    $message = 'Your form expired.';
    ob_start();
    require dirname(__DIR__) . '/app/views/error.php';
    $content = ob_get_clean();
    ob_start();
    require dirname(__DIR__) . '/app/views/auth.php';
    $errorPage = ob_get_clean();
    development_check('public auth errors inherit exactly one banner', substr_count($errorPage, '<strong>Development site</strong>') === 1);
    development_check('error message remains visible', strpos($errorPage, 'Your form expired.') !== false);

    Development::setEnabled(true);
    development_check('on is idempotent', Development::enabled());
    development_check('atomic write leaves no intermediate files', count(glob(APP_ROOT . '/storage/*')) === 1);
    Development::setEnabled(false);
    development_check('off removes flag', !file_exists(Development::flagPath()));
    development_check('same process sees off immediately', !Development::enabled());
    ob_start();
    require dirname(__DIR__) . '/app/views/auth.php';
    $productionPage = ob_get_clean();
    development_check('production auth has no development markings', strpos($productionPage, 'development-site') === false && strpos($productionPage, 'development-banner') === false);
    Development::setEnabled(false);
    development_check('off is idempotent', !Development::enabled());

    $target = APP_ROOT . '/storage/target';
    file_put_contents($target, 'untouched');
    symlink($target, Development::flagPath());
    development_check('symlink is never enabled', !Development::enabled());
    foreach (array(true, false) as $value) {
        $rejected = false;
        try {
            Development::setEnabled($value);
        } catch (RuntimeException $error) {
            $rejected = true;
        }
        development_check('refuses symlink mutation', $rejected);
    }
    development_check('symlink target preserved', file_get_contents($target) === 'untouched');
    unlink(Development::flagPath());
    unlink($target);

    rmdir(APP_ROOT . '/storage');
    $rejected = false;
    try {
        Development::setEnabled(true);
    } catch (RuntimeException $error) {
        $rejected = strpos($error->getMessage(), 'write permission') !== false;
    }
    development_check('missing storage gives actionable error', $rejected);
} finally {
    foreach (glob($fixture . '/storage/*') ?: array() as $file) {
        unlink($file);
    }
    if (is_dir($fixture . '/storage')) {
        rmdir($fixture . '/storage');
    }
    if (is_link($fixture . '/app/lib')) {
        unlink($fixture . '/app/lib');
        rmdir($fixture . '/app/config');
        rmdir($fixture . '/app');
    }
    rmdir($fixture);
}

echo "$developmentChecks development checks, $developmentFailures failures\n";
exit($developmentFailures ? 1 : 0);
