<?php
defined('APP_ROOT') || exit;

// Only POST (with CSRF, verified by app/front.php) can sign out – avoids logout CSRF via <img src>.
if (!is_post()) {
    redirect('');
}
audit('auth.logout', 'user', auth_id());
logout_user();
session_boot();
flash('success', 'You have been signed out.');
redirect('login');
