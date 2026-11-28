<?php
defined('APP_ROOT') || exit;

/*
 * Identifier-first sign in:
 *   1. the user types a username or email and presses Continue;
 *   2. JS asks (action=lookup) whether that account has a passkey and
 *      animates in either "Sign in with passkey" or the password field.
 * Without JavaScript the password field is simply shown straight away.
 */

page(['title' => 'Sign in', 'layout' => 'auth']);

$next = (string) (is_post() ? str_in('next', 255) : query('next', ''));
if (!preg_match('#^/[a-z0-9][a-z0-9/\-]*$#', $next)) {
    $next = '';
}

if (auth_user()) {
    redirect($next ?: '');
}

/** Lookups are logged in login_attempts with success = 2 so they never count as failures. */
const LOGIN_LOOKUP_MARK = 2;

$ajax = static function (array $data, int $status = 200): never {
    $data['csrf'] = csrf_token();
    json_response($data, $status);
};

if (is_post()) {
    $action = enum_in('action', ['login', 'lookup', 'passkey_options', 'passkey_verify'], 'login');
    $identifier = mb_strtolower(trim((string) str_in('identifier', 190)));

    if ($action === 'lookup' || $action === 'passkey_options') {
        $since = date('Y-m-d H:i:s', time() - 15 * 60);
        $lookups = (int) DB::value('SELECT COUNT(*) FROM login_attempts WHERE ip = :ip AND success = :m AND created_at > :s', ['ip' => client_ip(), 'm' => LOGIN_LOOKUP_MARK, 's' => $since]);
        $user = find_login_user($identifier);
        if ($lookups >= 60 || login_throttled($user ? (string) $user['email'] : $identifier)) {
            $ajax(['error' => 'Too many attempts. Please wait a few minutes and try again.'], 429);
        }
        DB::insert('login_attempts', ['ip' => client_ip(), 'email' => null, 'success' => LOGIN_LOOKUP_MARK]);
        $keys = $user && (int) $user['is_active'] === 1 ? user_passkeys((int) $user['id']) : [];
        if ($action === 'lookup') {
            $ajax(['passkey' => (bool) $keys]);
        }
        if (!$keys) {
            $ajax(['error' => 'No passkey is registered for that account.'], 404);
        }
        $ajax(['options' => WebAuthn::authenticationOptions((int) $user['id'], $keys)]);
    }

    if ($action === 'passkey_verify') {
        $userId = WebAuthn::pendingLoginUser();
        $credId = (string) str_in('id', 400);
        $cred = $userId ? DB::one('SELECT * FROM user_passkeys WHERE credential_id = :c AND user_id = :u', ['c' => $credId, 'u' => $userId]) : null;
        $user = $cred ? DB::one('SELECT id, email, password_hash, is_active FROM users WHERE id = :id AND deleted_at IS NULL', ['id' => $userId]) : null;
        try {
            if (!$cred || !$user || (int) $user['is_active'] !== 1) {
                throw new WebAuthnException('That passkey is not registered for this account.');
            }
            if (login_throttled((string) $user['email'])) {
                throw new WebAuthnException('Too many failed attempts. Please wait a few minutes and try again.');
            }
            $count = WebAuthn::verifyAuthentication(
                $cred,
                WebAuthn::b64uDecode((string) str_in('clientDataJSON', 4000)),
                WebAuthn::b64uDecode((string) str_in('authenticatorData', 4000)),
                WebAuthn::b64uDecode((string) str_in('signature', 2000))
            );
        } catch (WebAuthnException $ex) {
            DB::insert('login_attempts', ['ip' => client_ip(), 'email' => $user ? $user['email'] : null, 'success' => 0]);
            $ajax(['error' => $ex->getMessage()], 422);
        }
        DB::update('user_passkeys', ['sign_count' => $count, 'last_used_at' => date('Y-m-d H:i:s')], ['id' => $cred['id']]);
        DB::insert('login_attempts', ['ip' => client_ip(), 'email' => $user['email'], 'success' => 1]);
        login_user((int) $user['id'], (string) $user['password_hash']);
        audit('auth.login', 'user', (int) $user['id'], ['method' => 'passkey', 'passkey' => $cred['name']]);
        json_response(['redirect' => url($next ?: '')]);
    }

    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $result = attempt_login($identifier, $password);
    if (is_int($result)) {
        audit('auth.login', 'user', $result, ['method' => 'password']);
        redirect($next ?: '');
    }
    fail_back(['password' => $result], 'login', $next ? ['next' => $next] : []);
}

$hasError = (bool) errors();
?>
<div class="card card-md">
    <div class="card-status-top bg-primary"></div>
    <div class="card-body">
        <h2 class="h2 text-center mb-1">Sign in to your account</h2>
        <p class="text-secondary text-center mb-4" data-login-subtitle>Enter your username or email to continue.</p>
        <form method="post" action="<?= e(url('login')) ?>" autocomplete="on" class="login-flow" data-login-flow data-no-loader
              data-step="<?= $hasError ? 'password' : 'identify' ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="next" value="<?= e($next) ?>">
            <input type="hidden" name="action" value="login">

            <div class="mb-3">
                <label class="form-label" for="f_identifier">Username or email</label>
                <div class="input-group input-group-flat">
                    <span class="input-group-text"><?= icon('user') ?></span>
                    <input type="text" name="identifier" id="f_identifier" class="form-control" required maxlength="190"
                           autocomplete="username webauthn" autocapitalize="none" spellcheck="false" autofocus
                           placeholder="you@example.com or username" value="<?= e((string) old('identifier', '')) ?>">
                    <span class="input-group-text login-change">
                        <a href="#" class="link-secondary" data-login-change title="Use a different account" aria-label="Use a different account"><?= icon('pencil') ?></a>
                    </span>
                </div>
            </div>

            <div class="login-step" data-login-panel="identify">
                <div class="login-step-inner">
                    <button type="submit" class="btn btn-primary w-100" data-login-continue>
                        <span class="spinner-border spinner-border-sm me-2 d-none" role="status"></span>Continue <?= icon('arrow-right', 'ms-1') ?>
                    </button>
                </div>
            </div>

            <div class="login-step" data-login-panel="passkey">
                <div class="login-step-inner">
                    <button type="button" class="btn btn-primary btn-lg w-100" data-login-passkey>
                        <span class="spinner-border spinner-border-sm me-2 d-none" role="status"></span><?= icon('fingerprint', 'me-2') ?>Sign in with passkey
                    </button>
                    <div class="text-center mt-3">
                        <a href="#" class="link-secondary small" data-login-use-password><?= icon('key', 'me-1') ?>Use my password instead</a>
                    </div>
                </div>
            </div>

            <div class="login-step" data-login-panel="password">
                <div class="login-step-inner">
                    <?= form_input('password', 'Password', '', ['type' => 'password', 'icon' => 'lock', 'autocomplete' => 'current-password', 'placeholder' => 'Your password', 'attrs' => ['data-login-password' => true]]) ?>
                    <button type="submit" class="btn btn-primary w-100"><?= icon('login', 'me-1') ?> Sign in</button>
                    <div class="text-center mt-3 d-none" data-login-passkey-link>
                        <a href="#" class="link-secondary small" data-login-use-passkey><?= icon('fingerprint', 'me-1') ?>Use a passkey instead</a>
                    </div>
                </div>
            </div>

            <div class="alert alert-danger mt-3 mb-0 d-none" role="alert" data-login-error></div>
        </form>
    </div>
</div>
<div class="text-center text-secondary mt-3 small">Forgotten your password? Ask an administrator to reset it.</div>
