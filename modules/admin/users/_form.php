<?php
defined('APP_ROOT') || exit;
/** @var array $user */
$editing = !empty($user['id']);
$cancel = url($editing ? 'admin/users/' . $user['id'] : 'admin/users');
$minPw = (int) config('security.password_min_length', 10);
?>
<form method="post" class="card" autocomplete="off">
    <?= csrf_field() ?>
    <div class="card-header"><h3 class="card-title"><?= icon('user', 'me-2') ?>Profile</h3></div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6"><?= form_input('first_name', 'First name', $user['first_name'] ?? '', ['required' => true, 'maxlength' => 100, 'icon' => 'user']) ?></div>
            <div class="col-md-6"><?= form_input('last_name', 'Last name', $user['last_name'] ?? '', ['maxlength' => 100]) ?></div>
            <div class="col-md-6"><?= form_input('email', 'Email', $user['email'] ?? '', ['type' => 'email', 'required' => true, 'maxlength' => 190, 'icon' => 'mail', 'autocomplete' => 'off']) ?></div>
            <div class="col-md-6"><?= form_input('username', 'Username', $user['username'] ?? '', ['maxlength' => 50, 'icon' => 'at', 'autocomplete' => 'off', 'hint' => 'Optional – can be used instead of the email to sign in.']) ?></div>
            <div class="col-md-6"><?= form_select('role_id', 'Role', admin_role_options(), $user['role_id'] ?? null, ['required' => true, 'empty' => '— Choose a role —']) ?></div>
            <div class="col-md-4"><?= form_input('job_title', 'Job title', $user['job_title'] ?? '', ['maxlength' => 120, 'icon' => 'briefcase']) ?></div>
            <div class="col-md-4"><?= form_input('phone', 'Phone', $user['phone'] ?? '', ['type' => 'tel', 'maxlength' => 50, 'icon' => 'phone']) ?></div>
            <div class="col-md-4"><?= form_color('color', 'Colour', $user['color'] ?? '#066fd1', ['hint' => 'Used for the avatar and calendars.']) ?></div>
        </div>
    </div>
    <div class="card-header border-top"><h3 class="card-title"><?= icon('key', 'me-2') ?><?= $editing ? 'Reset password' : 'Temporary password' ?></h3></div>
    <div class="card-body">
        <?php if ($editing): ?>
            <p class="text-secondary">Leave blank to keep the current password. Setting a new one signs the user out everywhere.</p>
        <?php endif; ?>
        <div class="row">
            <div class="col-md-6"><?= form_input('password', 'Password', '', ['type' => 'password', 'required' => !$editing, 'autocomplete' => 'new-password', 'maxlength' => 200, 'icon' => 'lock', 'hint' => "At least {$minPw} characters with letters and numbers."]) ?></div>
            <div class="col-md-6"><?= form_input('password_confirm', 'Confirm password', '', ['type' => 'password', 'required' => !$editing, 'autocomplete' => 'new-password', 'maxlength' => 200, 'icon' => 'lock-check']) ?></div>
        </div>
        <div class="row">
            <div class="col-md-6"><?= form_switch('must_change_password', 'Must change password at next sign-in', $user['must_change_password'] ?? 1) ?></div>
            <div class="col-md-6">
                <?= form_switch('is_active', 'Active', $user['is_active'] ?? 1, ['hint' => 'Inactive users cannot sign in.']) ?>
                <?php if ($err = error_for('is_active')): ?><div class="invalid-feedback d-block mt-n2 mb-3"><?= e($err) ?></div><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="card-footer text-end">
        <a href="<?= e($cancel) ?>" class="btn btn-link">Cancel</a>
        <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save</button>
    </div>
</form>
