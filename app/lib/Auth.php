<?php
defined('APP_ROOT') || exit;

/* ==========================================================================
 * Sessions & authentication
 * ======================================================================== */

function is_https(): bool
{
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function session_boot(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.sid_length', '48');
    ini_set('session.sid_bits_per_character', '6');
    session_name((string) config('security.session_name', 'rms_session'));
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => base_path() . '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();

    // Idle timeout
    $idle = (int) config('security.session_idle_mins', 120) * 60;
    $now = time();
    if (isset($_SESSION['_last']) && $now - (int) $_SESSION['_last'] > $idle) {
        $_SESSION = [];
        session_regenerate_id(true);
        flash('warning', 'Your session expired, please sign in again.');
    }
    // Background live polls must not keep an idle session alive (see app/pages/live.php).
    if (!isset($_SESSION['_last']) || live_poll_mode() !== 'passive') {
        $_SESSION['_last'] = $now;
    }
}

/** 'active' | 'passive' for live-update polls (X-Live-Poll header), '' for normal requests. */
function live_poll_mode(): string
{
    $mode = strtolower((string) ($_SERVER['HTTP_X_LIVE_POLL'] ?? ''));
    return in_array($mode, ['active', 'passive'], true) ? $mode : '';
}

/** Seconds until the idle timeout signs the current session out. */
function session_expires_in(?int $now = null): int
{
    $idle = (int) config('security.session_idle_mins', 120) * 60;
    $last = (int) ($_SESSION['_last'] ?? ($now ?? time()));
    return max(0, $idle - (($now ?? time()) - $last));
}

/** The signed-in user (fresh from the DB each request so disabling a user is instant). */
function auth_user(): ?array
{
    static $user = false;
    if ($user === '__reset__') {
        $user = false;
    }
    if ($user !== false) {
        return $user;
    }
    $user = null;
    $id = (int) ($_SESSION['user_id'] ?? 0);
    if ($id > 0) {
        $row = DB::one(
            'SELECT u.*, r.name AS role_name, r.permissions AS role_permissions, r.color AS role_color
               FROM users u LEFT JOIN roles r ON r.id = u.role_id
              WHERE u.id = :id AND u.is_active = 1 AND u.deleted_at IS NULL',
            ['id' => $id]
        );
        if ($row && hash_equals((string) ($_SESSION['pw_fingerprint'] ?? ''), password_fingerprint($row['password_hash']))) {
            unset($row['password_hash']);
            $perms = json_decode((string) $row['role_permissions'], true);
            $row['permissions'] = is_array($perms) ? $perms : [];
            $user = $row;
        } else {
            unset($_SESSION['user_id']);
        }
    }
    return $user;
}

function auth_id(): ?int
{
    $u = auth_user();
    return $u ? (int) $u['id'] : null;
}

/** Changing a password invalidates every other session for that user. */
function password_fingerprint(string $hash): string
{
    return hash('sha256', $hash);
}

/** Instance-wide financial visibility and mutation policy; existing installs stay enabled. */
function values_enabled(): bool
{
    return (string) setting('business.values_enabled', '1') === '1';
}

function can(string $permission): bool
{
    if (!values_enabled() && ($permission === 'projects.finance' || $permission === 'reports.finance')) {
        return false;
    }
    $u = auth_user();
    if (!$u) {
        return false;
    }
    return in_array('*', $u['permissions'], true) || in_array($permission, $u['permissions'], true);
}

/** True only for roles holding the wildcard ('*') permission, i.e. administrators. */
function is_admin(): bool
{
    $u = auth_user();
    return $u && in_array('*', (array) ($u['permissions'] ?? []), true);
}

function require_perm(string $permission): void
{
    if (!can($permission)) {
        abort(403, 'You do not have permission to do that.');
    }
}

function login_throttled(string $email): bool
{
    $window = (int) config('security.login_window_mins', 15);
    $max = (int) config('security.login_max_attempts', 5);
    $since = date('Y-m-d H:i:s', time() - $window * 60);
    $byEmail = (int) DB::value(
        'SELECT COUNT(*) FROM login_attempts WHERE email = :e AND success = 0 AND created_at > :s',
        ['e' => $email, 's' => $since]
    );
    $byIp = (int) DB::value(
        'SELECT COUNT(*) FROM login_attempts WHERE ip = :ip AND success = 0 AND created_at > :s',
        ['ip' => client_ip(), 's' => $since]
    );
    return $byEmail >= $max || $byIp >= $max * 4;
}

/** Find an active-or-not, non-deleted user by email address or username. */
function find_login_user(string $identifier): ?array
{
    $identifier = mb_strtolower(trim($identifier));
    if ($identifier === '' || mb_strlen($identifier) > 190) {
        return null;
    }
    $col = str_contains($identifier, '@') ? 'email' : 'username';
    return DB::one("SELECT id, email, username, first_name, last_name, password_hash, passkey_handle, is_active FROM users WHERE {$col} = :v AND deleted_at IS NULL", ['v' => $identifier]);
}

/** Returns the user id on success, or an error string. $email may also be a username. */
function attempt_login(string $email, string $password): int|string
{
    $user = find_login_user($email);
    // attempts are logged against the account's email so username and email share one throttle
    $email = $user ? (string) $user['email'] : mb_strtolower(trim($email));
    if (login_throttled($email)) {
        return 'Too many failed attempts. Please wait a few minutes and try again.';
    }
    // Always run password_verify to keep timing consistent for unknown emails.
    $hash = $user['password_hash'] ?? '$2y$10$NCbx0tglQtph0NqBVBxQKOz0xHK3FvY/5fkrT8lCgGWkCyUe7Cld2';
    $ok = password_verify($password, $hash) && $user && (int) $user['is_active'] === 1;

    DB::insert('login_attempts', ['ip' => client_ip(), 'email' => mb_substr($email, 0, 190), 'success' => $ok ? 1 : 0]);
    if (!$ok) {
        return 'Incorrect username, email or password.';
    }
    if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
        $user['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        DB::update('users', ['password_hash' => $user['password_hash']], ['id' => $user['id']]);
    }
    login_user((int) $user['id'], $user['password_hash']);
    return (int) $user['id'];
}

/* ==========================================================================
 * Passkeys
 * ======================================================================== */

/** @return array[] passkeys registered by the user, newest first. */
function user_passkeys(int $userId): array
{
    return DB::all('SELECT * FROM user_passkeys WHERE user_id = :u ORDER BY created_at DESC', ['u' => $userId]);
}

/** Stable random WebAuthn user handle (16 bytes), created on first use. */
function user_passkey_handle(int $userId): string
{
    $hex = (string) DB::value('SELECT passkey_handle FROM users WHERE id = :id', ['id' => $userId]);
    if (!preg_match('/^[0-9a-f]{32}$/', $hex)) {
        $hex = bin2hex(random_bytes(16));
        DB::update('users', ['passkey_handle' => $hex], ['id' => $userId]);
    }
    return (string) hex2bin($hex);
}

function login_user(int $id, string $passwordHash): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = $id;
    $_SESSION['pw_fingerprint'] = password_fingerprint($passwordHash);
    unset($_SESSION['_csrf']);
    DB::update('users', ['last_login_at' => date('Y-m-d H:i:s')], ['id' => $id]);
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 42000, 'path' => $p['path'], 'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
    }
    session_destroy();
}

/** Validate a new password; returns an error message or null. */
function password_problem(string $pw, string $confirm): ?string
{
    $min = (int) config('security.password_min_length', 10);
    if (mb_strlen($pw) < $min) {
        return "Passwords must be at least {$min} characters.";
    }
    if (mb_strlen($pw) > 200) {
        return 'Password is too long.';
    }
    if ($pw !== $confirm) {
        return 'Passwords do not match.';
    }
    if (!preg_match('/[A-Za-z]/', $pw) || !preg_match('/\d/', $pw)) {
        return 'Use a mix of letters and numbers.';
    }
    return null;
}

/** Normalise a submitted username: lower-case, '' becomes null. */
function username_in(string $key = 'username'): ?string
{
    $u = mb_strtolower(str_in($key, 50));
    return $u === '' ? null : $u;
}

/** Validation message for a username (null when fine). */
function username_problem(?string $username, int $exceptUserId = 0): ?string
{
    if ($username === null) {
        return null;
    }
    if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,49}$/', $username)) {
        return 'Use 3–50 letters, numbers, dots, dashes or underscores.';
    }
    if (DB::value('SELECT id FROM users WHERE username = :u AND id <> :id', ['u' => $username, 'id' => $exceptUserId])) {
        return 'That username is already taken.';
    }
    return null;
}
