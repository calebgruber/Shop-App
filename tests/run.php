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

echo "Passkeys (WebAuthn)\n";
/** Tiny CBOR encoder for test fixtures (ints, byte/text strings, maps). */
function cbor_enc(mixed $v): string
{
    $head = static function (int $major, int $n): string {
        if ($n < 24) { return chr(($major << 5) | $n); }
        if ($n < 256) { return chr(($major << 5) | 24) . chr($n); }
        return chr(($major << 5) | 25) . pack('n', $n);
    };
    if (is_int($v)) { return $v >= 0 ? $head(0, $v) : $head(1, -1 - $v); }
    if (is_array($v)) {
        $out = $head(5, count($v));
        foreach ($v as $k => $x) { $out .= cbor_enc($k) . cbor_enc($x); }
        return $out;
    }
    if ($v instanceof stdClass) { return $head(3, strlen($v->s)) . $v->s; } // text string
    return $head(2, strlen((string) $v)) . $v; // byte string
}
$txt = static function (string $s): stdClass { $o = new stdClass(); $o->s = $s; return $o; };

$savedConfig = $GLOBALS['APP_CONFIG'] ?? [];
$GLOBALS['APP_CONFIG']['base_url'] = 'https://shop.example.com';
$_SESSION = [];
same('origin from base_url', 'https://shop.example.com', WebAuthn::origin());
same('rp id', 'shop.example.com', WebAuthn::rpId());
same('b64u round trip', "\x00\xff\xfe binary", WebAuthn::b64uDecode(WebAuthn::b64uEncode("\x00\xff\xfe binary")));

$key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
$ec = openssl_pkey_get_details($key)['ec'];
$credId = random_bytes(32);
$cose = [1 => 2, 3 => -7, -1 => 1, -2 => str_pad($ec['x'], 32, "\0", STR_PAD_LEFT), -3 => str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)];
$rpHash = hash('sha256', 'shop.example.com', true);

$opts = WebAuthn::registrationOptions(['id' => 7, 'email' => 'a@b.c', 'first_name' => 'A', 'last_name' => 'B'], random_bytes(16), []);
$clientData = json_encode(['type' => 'webauthn.create', 'challenge' => $opts['challenge'], 'origin' => 'https://shop.example.com']);
$authData = $rpHash . chr(0x45) . pack('N', 0) . str_repeat("\0", 16) . pack('n', strlen($credId)) . $credId . cbor_enc($cose);
// attestation object: {"fmt": "none", "attStmt": {}, "authData": bytes}
$att = "\xa3" . cbor_enc($txt('fmt')) . cbor_enc($txt('none')) . cbor_enc($txt('attStmt')) . "\xa0" . cbor_enc($txt('authData')) . cbor_enc($authData);
$reg = WebAuthn::verifyRegistration(7, $clientData, $att);
same('registration credential id', WebAuthn::b64uEncode($credId), $reg['credential_id']);
check('registration yields PEM key', str_contains($reg['public_key'], 'BEGIN PUBLIC KEY'));

try {
    WebAuthn::verifyRegistration(7, $clientData, $att);
    check('registration challenge is single use', false);
} catch (WebAuthnException) {
    check('registration challenge is single use', true);
}

$row = ['user_id' => 7, 'credential_id' => $reg['credential_id'], 'public_key' => $reg['public_key'], 'sign_count' => 0, 'transports' => 'internal'];
$sign = static function (string $type, string $origin, int $count, string $rp = 'shop.example.com', int $flags = 0x05) use ($row, $key): array {
    $o = WebAuthn::authenticationOptions(7, [$row]);
    $cd = json_encode(['type' => $type, 'challenge' => $o['challenge'], 'origin' => $origin]);
    $ad = hash('sha256', $rp, true) . chr($flags) . pack('N', $count);
    openssl_sign($ad . hash('sha256', $cd, true), $sig, $key, OPENSSL_ALGO_SHA256);
    return [$cd, $ad, $sig];
};
[$cd, $ad, $sig] = $sign('webauthn.get', 'https://shop.example.com', 5);
same('valid assertion returns new sign count', 5, WebAuthn::verifyAuthentication($row, $cd, $ad, $sig));

$rejects = [
    'wrong origin'        => $sign('webauthn.get', 'https://evil.example.com', 6),
    'wrong rp id'         => $sign('webauthn.get', 'https://shop.example.com', 6, 'evil.example.com'),
    'wrong type'          => $sign('webauthn.create', 'https://shop.example.com', 6),
    'no user verification'=> $sign('webauthn.get', 'https://shop.example.com', 6, 'shop.example.com', 0x01),
];
foreach ($rejects as $label => [$cd, $ad, $sig]) {
    try {
        WebAuthn::verifyAuthentication($row, $cd, $ad, $sig);
        check("rejects $label", false);
    } catch (WebAuthnException) {
        check("rejects $label", true);
    }
}
[$cd, $ad, $sig] = $sign('webauthn.get', 'https://shop.example.com', 6);
try {
    WebAuthn::verifyAuthentication($row, $cd, $ad, $sig . 'x');
    check('rejects bad signature', false);
} catch (WebAuthnException) {
    check('rejects bad signature', true);
}
[$cd, $ad, $sig] = $sign('webauthn.get', 'https://shop.example.com', 3);
try {
    WebAuthn::verifyAuthentication(['sign_count' => 5] + $row, $cd, $ad, $sig);
    check('rejects sign counter going backwards', false);
} catch (WebAuthnException) {
    check('rejects sign counter going backwards', true);
}
[$cd, $ad, $sig] = $sign('webauthn.get', 'https://shop.example.com', 9);
try {
    WebAuthn::verifyAuthentication(['user_id' => 8] + $row, $cd, $ad, $sig);
    check('rejects passkey of another user', false);
} catch (WebAuthnException) {
    check('rejects passkey of another user', true);
}
$rsa = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$rd = openssl_pkey_get_details($rsa);
same('RSA COSE key converts to the same PEM', trim($rd['key']), trim(WebAuthn::coseToPem([1 => 3, 3 => -257, -1 => $rd['rsa']['n'], -2 => $rd['rsa']['e']])));
same('EC COSE key converts to the same PEM', trim(openssl_pkey_get_details($key)['key']), trim(WebAuthn::coseToPem($cose)));
$GLOBALS['APP_CONFIG'] = $savedConfig;
$_SESSION = [];

echo "\n" . ($fail === 0 ? "\033[32mAll $pass tests passed\033[0m" : "\033[31m$fail failed\033[0m, $pass passed") . "\n";
exit($fail === 0 ? 0 : 1);
