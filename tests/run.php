<?php
/**
 * Dependency-free CLI test runner.  Usage:  php tests/run.php
 *
 * Covers the security-critical and business-critical pure functions:
 * routing, HTML sanitising, SQL splitting, input helpers, pricing.
 * Works with or without a configured database.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

$pass = 0;
$fail = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  \033[32m✔\033[0m $name\n";
    } else {
        $fail++;
        echo "  \033[31m✘ $name\033[0m" . ($detail !== '' ? "\n      $detail" : '') . "\n";
    }
}
function same(string $name, mixed $expected, mixed $actual): void
{
    check($name, $expected === $actual, 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

echo "Router\n";
$r = Router::resolve('/');
same('home page', APP_ROOT . '/app/pages/home.php', $r['file']);
$r = Router::resolve('/login');
same('system page', APP_ROOT . '/app/pages/login.php', $r['file']);
$r = Router::resolve('/projects/clients');
same('module list page', realpath(APP_ROOT . '/modules/projects/clients/index.php'), $r['file']);
same('module key', 'projects', $r['module']);
same('menu page', 'clients', $r['page']);
$r = Router::resolve('/projects/clients/42');
same('id maps to view.php', realpath(APP_ROOT . '/modules/projects/clients/view.php'), $r['file']);
same('id parsed', 42, $r['id']);
$r = Router::resolve('/projects/clients/42/edit');
same('id + action maps to edit.php', realpath(APP_ROOT . '/modules/projects/clients/edit.php'), $r['file']);
same('ids list', [42], $r['ids']);
same('partials are not routable', 404, Router::resolve('/projects/clients/_form')['status']);
same('path traversal rejected', 404, Router::resolve('/projects/../../app/config/config')['status']);
same('encoded traversal rejected', 404, Router::resolve('/projects/%2e%2e/%2e%2e/index')['status']);
same('uppercase rejected', 404, Router::resolve('/Projects')['status']);
same('unknown module 404', 404, Router::resolve('/nope/thing')['status']);
same('dotfile rejected', 404, Router::resolve('/projects/.htaccess')['status']);

echo "clean_html\n";
$x = clean_html('<p onclick="x()">Hi<script>alert(1)</script></p>');
check('strips scripts and handlers', !str_contains($x, 'script') && !str_contains($x, 'onclick') && str_contains($x, '<p>Hi</p>'), $x);
$x = clean_html('<a href="javascript:alert(1)">x</a><a href="//evil.example">y</a><a href="https://ok.example" target="_self">z</a>');
check('drops javascript: and protocol-relative links', !str_contains($x, 'javascript') && !str_contains($x, 'evil'), $x);
check('external links get rel noopener', str_contains($x, 'rel="noopener noreferrer"'), $x);
$x = clean_html('<img src="x" onerror="alert(1)"><iframe src="https://x"></iframe><svg onload="a()"></svg>');
check('removes iframes, svg and onerror', !str_contains($x, 'iframe') && !str_contains($x, 'onerror') && !str_contains($x, 'svg'), $x);
$x = clean_html('<custom><b>bold</b></custom><div style="background:url(javascript:x)">d</div>');
check('unwraps unknown tags, strips style', str_contains($x, '<b>bold</b>') && !str_contains($x, 'style'), $x);

echo "DB::splitSql\n";
$parts = DB::splitSql("-- comment\nCREATE TABLE a (x INT);\nINSERT INTO a VALUES ('semi;colon'), ('it''s');\n\n");
same('splits into statements', 2, count($parts));
check('keeps quoted semicolons', str_contains($parts[1] ?? '', "'semi;colon'"));

echo "Escaping & inputs\n";
same('e() escapes quotes', '&lt;a href=&quot;x&quot;&gt;&#039;', e('<a href="x">\''));
same('hex_color valid', '#ff0000', hex_color('#FF0000'));
same('hex_color invalid falls back', '#066fd1', hex_color('red;background:url(x)'));
$_POST = ['n' => '12', 'bad' => '12abc', 'd' => '2026-02-30', 'ok' => '2026-02-03', 'c' => 'javascript:alert(1)', 'u' => 'https://example.com', 'e' => ['x']];
same('int_in parses ints', 12, int_in('n'));
same('int_in rejects junk', null, int_in('bad'));
same('date_in rejects impossible dates', null, date_in('d'));
same('date_in accepts valid dates', '2026-02-03', date_in('ok'));
same('url_in rejects javascript:', '', url_in('c'));
same('url_in keeps https', 'https://example.com', url_in('u'));
same('str_in ignores arrays', '', str_in('e'));
$_POST = [];

echo "Pricing\n";
same('1 day', 10.0, hire_price(10, 40, 1));
same('1 week', 40.0, hire_price(10, 40, 7));
same('10 days = week + 3 days', 70.0, hire_price(10, 40, 10));
same('remainder capped at week rate', 80.0, hire_price(10, 40, 13));
same('no week rate uses 7 x day rate', 80.0, hire_price(10, 0, 8, null, 0));
same('discount applied', 35.0, hire_price(10, 40, 10, null, 50));
same('custom price overrides', 99.0, hire_price(10, 40, 10, 99.0));
same('hire_days inclusive', 3, hire_days('2026-01-01 10:00:00', '2026-01-03 09:00:00'));
same('hire_days min 1', 1, hire_days(null, null));

echo "\n" . ($fail === 0 ? "\033[32mAll $pass tests passed\033[0m" : "\033[31m$fail failed\033[0m, $pass passed") . "\n";
exit($fail === 0 ? 0 : 1);
