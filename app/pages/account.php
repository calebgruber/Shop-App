<?php
defined('APP_ROOT') || exit;

$user = auth_user();
$uid = (int) $user['id'];
$tab = enum_in('tab', ['profile', 'security', 'appearance'], 'profile', 'get');

if (is_post()) {
    $action = enum_in('action', ['profile', 'password', 'appearance', 'theme', 'passkey_options', 'passkey_register', 'passkey_rename', 'passkey_delete']);

    if ($action === 'passkey_options') {
        $existing = array_column(user_passkeys($uid), 'credential_id');
        if (count($existing) >= 20) {
            json_response(['error' => 'You can register up to 20 passkeys.', 'csrf' => csrf_token()], 422);
        }
        json_response(['options' => WebAuthn::registrationOptions($user, user_passkey_handle($uid), $existing), 'csrf' => csrf_token()]);
    }

    if ($action === 'passkey_register') {
        try {
            $cred = WebAuthn::verifyRegistration(
                $uid,
                WebAuthn::b64uDecode(str_in('clientDataJSON', 4000)),
                WebAuthn::b64uDecode(str_in('attestationObject', 16000))
            );
        } catch (WebAuthnException $ex) {
            json_response(['error' => $ex->getMessage(), 'csrf' => csrf_token()], 422);
        }
        if (DB::value('SELECT id FROM user_passkeys WHERE credential_id = :c', ['c' => $cred['credential_id']])) {
            json_response(['error' => 'That passkey is already registered.', 'csrf' => csrf_token()], 422);
        }
        $transports = implode(',', array_intersect(explode(',', str_in('transports', 100)), ['usb', 'nfc', 'ble', 'internal', 'hybrid', 'smart-card']));
        $id = DB::insert('user_passkeys', [
            'user_id'       => $uid,
            'name'          => str_in('passkey_name', 100) ?: 'Passkey',
            'credential_id' => $cred['credential_id'],
            'public_key'    => $cred['public_key'],
            'sign_count'    => $cred['sign_count'],
            'transports'    => $transports ?: null,
        ]);
        audit('user.passkey_add', 'user', $uid, ['passkey_id' => $id]);
        flash('success', 'Passkey added. Next time just enter your username or email and choose "Sign in with passkey".');
        json_response(['redirect' => url('account', ['tab' => 'security'])]);
    }

    if ($action === 'passkey_rename' || $action === 'passkey_delete') {
        $pk = DB::one('SELECT id, name FROM user_passkeys WHERE id = :id AND user_id = :u', ['id' => int_in('passkey_id'), 'u' => $uid]);
        if (!$pk) {
            abort(404);
        }
        if ($action === 'passkey_rename') {
            DB::update('user_passkeys', ['name' => str_in('passkey_name', 100) ?: 'Passkey'], ['id' => $pk['id']]);
            flash('success', 'Passkey renamed.');
        } else {
            DB::delete('user_passkeys', ['id' => $pk['id']]);
            audit('user.passkey_remove', 'user', $uid, ['name' => $pk['name']]);
            flash('success', 'Passkey removed.');
        }
        redirect('account', ['tab' => 'security']);
    }

    if ($action === 'theme') {
        $theme = enum_in('theme', ['light', 'dark', 'auto'], 'auto');
        DB::update('users', ['theme' => $theme], ['id' => $uid]);
        json_response(['ok' => true, 'theme' => $theme]);
    }

    if ($action === 'profile') {
        $data = [
            'first_name'        => str_in('first_name', 100),
            'last_name'         => str_in('last_name', 100),
            'phone'             => str_in('phone', 50) ?: null,
            'job_title'         => str_in('job_title', 120) ?: null,
            'color'             => color_in('color'),
            'bio'               => text_in('bio', 5000) ?: null,
            'emergency_contact' => str_in('emergency_contact', 255) ?: null,
            'username'          => username_in(),
        ];
        $errors = [];
        if ($data['first_name'] === '') {
            $errors['first_name'] = 'Please enter your first name.';
        }
        if ($p = username_problem($data['username'], $uid)) {
            $errors['username'] = $p;
        }
        if ($errors) {
            fail_back($errors);
        }
        DB::update('users', $data, ['id' => $uid]);
        audit('user.profile', 'user', $uid);
        flash('success', 'Profile saved.');
        redirect('account');
    }

    if ($action === 'password') {
        $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
        $new = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        $confirm = is_string($_POST['password_confirm'] ?? null) ? $_POST['password_confirm'] : '';
        $hash = (string) DB::value('SELECT password_hash FROM users WHERE id = :id', ['id' => $uid]);
        $errors = [];
        if (!password_verify($current, $hash)) {
            $errors['current_password'] = 'Your current password is incorrect.';
        } elseif ($p = password_problem($new, $confirm)) {
            $errors['password'] = $p;
        } elseif (password_verify($new, $hash)) {
            $errors['password'] = 'Choose a password different from the current one.';
        }
        if ($errors) {
            fail_back($errors, 'account?tab=security');
        }
        $newHash = password_hash($new, PASSWORD_DEFAULT);
        DB::update('users', ['password_hash' => $newHash, 'must_change_password' => 0], ['id' => $uid]);
        login_user($uid, $newHash); // new session id + fingerprint: other sessions are signed out
        audit('user.password', 'user', $uid);
        flash('success', 'Password changed. Any other sessions have been signed out.');
        redirect('account', ['tab' => 'security']);
    }

    if ($action === 'appearance') {
        DB::update('users', ['theme' => enum_in('theme', ['light', 'dark', 'auto'], 'auto')], ['id' => $uid]);
        flash('success', 'Appearance saved.');
        redirect('account', ['tab' => 'appearance']);
    }
    abort(400);
}

page([
    'title'    => 'My account',
    'pretitle' => full_name($user),
]);
$tabs = [
    'profile'    => ['label' => 'Profile', 'icon' => 'user', 'url' => url('account')],
    'security'   => ['label' => 'Password & security', 'icon' => 'lock', 'url' => url('account', ['tab' => 'security'])],
    'appearance' => ['label' => 'Appearance', 'icon' => 'palette', 'url' => url('account', ['tab' => 'appearance'])],
];
$recent = DB::all('SELECT ip, success, created_at FROM login_attempts WHERE email = :e AND success < 2 ORDER BY id DESC LIMIT 8', ['e' => $user['email']]);
$passkeys = user_passkeys($uid);
?>
<div class="row g-3">
    <div class="col-lg-4">
        <div class="card card-gradient" style="--tblr-card-gradient: <?= e(hex_color($user['color'])) ?>, <?= e(hex_color($user['color'])) ?>66">
            <div class="card-body text-center py-4">
                <?= avatar($user, 'xl') ?>
                <h3 class="mt-3 mb-1"><?= e(full_name($user)) ?></h3>
                <div class="text-secondary"><?= e($user['job_title'] ?: '—') ?></div>
                <div class="mt-3"><?= badge($user['role_name'] ?? 'No role', $user['role_color'] ?? null) ?></div>
            </div>
            <div class="card-body border-top small text-secondary">
                <div><?= icon('mail', 'me-1') ?><?= e($user['email']) ?></div>
                <div class="mt-1"><?= icon('clock', 'me-1') ?>Last sign-in <?= e(time_ago($user['last_login_at'])) ?></div>
            </div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><?= tabs($tabs, $tab) ?></div>
            <div class="card-body">
                <?php if ($tab === 'profile'): ?>
                    <form method="post" action="<?= e(url('account')) ?>">
                        <?= csrf_field() ?><input type="hidden" name="action" value="profile">
                        <div class="row">
                            <div class="col-md-6"><?= form_input('first_name', 'First name', $user['first_name'], ['required' => true]) ?></div>
                            <div class="col-md-6"><?= form_input('last_name', 'Last name', $user['last_name']) ?></div>
                            <div class="col-md-6"><?= form_input('username', 'Username', $user['username'] ?? '', ['icon' => 'at', 'maxlength' => 50, 'autocomplete' => 'username', 'hint' => 'Optional – sign in with this or your email.']) ?></div>
                            <div class="col-md-6"><?= form_input('email_display', 'Email', $user['email'], ['icon' => 'mail', 'attrs' => ['disabled' => true], 'hint' => 'An administrator can change your email.']) ?></div>
                            <div class="col-md-6"><?= form_input('job_title', 'Job title', $user['job_title'], ['icon' => 'briefcase']) ?></div>
                            <div class="col-md-6"><?= form_input('phone', 'Phone', $user['phone'], ['type' => 'tel', 'icon' => 'phone']) ?></div>
                            <div class="col-md-6"><?= form_color('color', 'Profile colour', $user['color'] ?: '#066fd1', ['hint' => 'Used for your avatar.']) ?></div>
                            <div class="col-md-6"><?= form_input('emergency_contact', 'Emergency contact', $user['emergency_contact'], ['icon' => 'first-aid-kit']) ?></div>
                        </div>
                        <?= form_textarea('bio', 'About me', $user['bio']) ?>
                        <button class="btn btn-primary" type="submit"><?= icon('device-floppy') ?> Save profile</button>
                    </form>
                <?php elseif ($tab === 'security'): ?>
                    <form method="post" action="<?= e(url('account')) ?>" class="mb-4" autocomplete="off">
                        <?= csrf_field() ?><input type="hidden" name="action" value="password">
                        <?php if ((int) $user['must_change_password'] === 1): ?>
                            <div class="alert alert-warning">An administrator has asked you to choose a new password.</div>
                        <?php endif; ?>
                        <?= form_input('current_password', 'Current password', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'current-password']) ?>
                        <div class="row">
                            <div class="col-md-6"><?= form_input('password', 'New password', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password', 'hint' => 'At least ' . (int) config('security.password_min_length', 10) . ' characters, letters and numbers.']) ?></div>
                            <div class="col-md-6"><?= form_input('password_confirm', 'Confirm new password', '', ['type' => 'password', 'required' => true, 'autocomplete' => 'new-password']) ?></div>
                        </div>
                        <button class="btn btn-primary" type="submit"><?= icon('key') ?> Change password</button>
                    </form>
                    <div class="d-flex align-items-center mb-2">
                        <h4 class="mb-0"><?= icon('fingerprint', 'me-1') ?>Passkeys</h4>
                        <span class="badge bg-primary-lt ms-2"><?= count($passkeys) ?></span>
                    </div>
                    <p class="text-secondary">Sign in with your fingerprint, face or device PIN instead of a password. Passkeys are stored on your device or password manager and can't be phished.</p>
                    <?php if ($passkeys): ?>
                        <div class="list-group list-group-flush border rounded mb-3">
                            <?php foreach ($passkeys as $pk): ?>
                                <div class="list-group-item">
                                    <div class="row align-items-center g-2">
                                        <div class="col-auto"><span class="avatar bg-primary-lt"><?= icon('fingerprint') ?></span></div>
                                        <div class="col">
                                            <form method="post" action="<?= e(url('account')) ?>" class="d-flex gap-2">
                                                <?= csrf_field() ?><input type="hidden" name="action" value="passkey_rename"><input type="hidden" name="passkey_id" value="<?= (int) $pk['id'] ?>">
                                                <input type="text" name="passkey_name" class="form-control form-control-sm" maxlength="100" value="<?= e($pk['name']) ?>" aria-label="Passkey name">
                                                <button type="submit" class="btn btn-sm btn-icon" title="Rename"><?= icon('check') ?></button>
                                            </form>
                                            <div class="small text-secondary mt-1">Added <?= e(fmt_date($pk['created_at'])) ?> · <?= $pk['last_used_at'] ? 'last used ' . e(time_ago($pk['last_used_at'])) : 'never used' ?></div>
                                        </div>
                                        <div class="col-auto"><?= post_button(url('account'), 'Remove', 'trash', 'btn-sm btn-outline-danger', ['action' => 'passkey_delete', 'passkey_id' => $pk['id']], 'Remove this passkey? You will no longer be able to sign in with it.') ?></div>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <form method="post" action="<?= e(url('account')) ?>" class="mb-4" data-passkey-register data-no-loader>
                        <div class="input-group">
                            <span class="input-group-text"><?= icon('device-mobile') ?></span>
                            <input type="text" name="passkey_name" class="form-control" maxlength="100" required placeholder="Name this passkey, e.g. Work laptop" aria-label="Passkey name">
                            <button type="submit" class="btn btn-primary"><?= icon('plus', 'me-1') ?>Add passkey</button>
                        </div>
                        <div class="alert alert-danger mt-2 mb-0 d-none" role="alert" data-passkey-error></div>
                    </form>
                    <h4>Recent sign-in activity</h4>
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead><tr><th>When</th><th>IP address</th><th>Result</th></tr></thead>
                            <tbody>
                            <?php foreach ($recent as $r): ?>
                                <tr>
                                    <td><?= e(fmt_date($r['created_at'], true)) ?></td>
                                    <td class="text-secondary"><?= e($r['ip']) ?></td>
                                    <td><?= $r['success'] ? badge('Success', '#2fb344') : badge('Failed', '#d63939') ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <form method="post" action="<?= e(url('account')) ?>">
                        <?= csrf_field() ?><input type="hidden" name="action" value="appearance">
                        <?= form_selectgroup('theme', 'Colour scheme', [
                            'light' => ['label' => 'Light', 'icon' => 'sun', 'sub' => 'Bright and clean'],
                            'dark'  => ['label' => 'Dark', 'icon' => 'moon', 'sub' => 'Easy on the eyes backstage'],
                            'auto'  => ['label' => 'Automatic', 'icon' => 'device-desktop', 'sub' => 'Follow my device'],
                        ], $user['theme'], ['boxes' => true]) ?>
                        <button class="btn btn-primary" type="submit"><?= icon('device-floppy') ?> Save</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
