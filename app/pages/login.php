<?php
defined('APP_ROOT') || exit;

page(['title' => 'Sign in', 'layout' => 'auth']);

$next = (string) (is_post() ? str_in('next', 255) : query('next', ''));
if (!preg_match('#^/[a-z0-9][a-z0-9/\-]*$#', $next)) {
    $next = '';
}

if (auth_user()) {
    redirect($next ?: '');
}

if (is_post()) {
    $email = str_in('email', 190);
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $result = attempt_login($email, $password);
    if (is_int($result)) {
        audit('auth.login', 'user', $result);
        redirect($next ?: '');
    }
    fail_back(['email' => $result], 'login');
}
?>
<div class="card card-md">
    <div class="card-status-top bg-primary"></div>
    <div class="card-body">
        <h2 class="h2 text-center mb-4">Sign in to your account</h2>
        <form method="post" action="<?= e(url('login')) ?>" autocomplete="on">
            <?= csrf_field() ?>
            <input type="hidden" name="next" value="<?= e($next) ?>">
            <?= form_input('email', 'Email address', '', ['type' => 'email', 'required' => true, 'icon' => 'mail', 'autocomplete' => 'username', 'placeholder' => 'you@example.com']) ?>
            <?= form_input('password', 'Password', '', ['type' => 'password', 'required' => true, 'icon' => 'lock', 'autocomplete' => 'current-password', 'placeholder' => 'Your password']) ?>
            <div class="form-footer">
                <button type="submit" class="btn btn-primary w-100"><?= icon('login') ?> Sign in</button>
            </div>
        </form>
    </div>
</div>
<div class="text-center text-secondary mt-3 small">Forgotten your password? Ask an administrator to reset it.</div>
