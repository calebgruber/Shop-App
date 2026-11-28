<?php
/** @var string $content */
defined('APP_ROOT') || exit;
$PAGE = $GLOBALS['APP_PAGE'];
$nonce = csp_nonce();
$business = APP_INSTALLED ? (string) setting('business.name', 'RMS') : 'RMS Installer';
$color = APP_INSTALLED ? hex_color((string) setting('appearance.primary', '#066fd1')) : '#066fd1';
?><!doctype html>
<html lang="en" data-bs-theme="light"<?= theme_attrs() ?> style="--tblr-primary: <?= e($color) ?>; --tblr-primary-rgb: <?= e(hex_rgb($color)) ?>;">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="base-url" content="<?= e(base_path()) ?>">
    <title><?= e($PAGE['title'] ?? 'Sign in') ?> · <?= e($business) ?></title>
    <link rel="icon" href="<?= e(url('assets/img/favicon.svg')) ?>" type="image/svg+xml">
    <link rel="stylesheet" href="<?= e(tabler_url('css/tabler.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(tabler_url('libs/tom-select/dist/css/tom-select.bootstrap5.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(tabler_url('css/tabler-vendors.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(tabler_url('css/tabler-themes.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(tabler_icons_url()) ?>">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="d-flex flex-column<?= Development::bodyClass() ?>">
<?= Development::banner() ?>
<?php if (brand_logo_path('background')): ?>
    <img class="app-auth-background" src="<?= e(url('logo', ['kind' => 'background', 'v' => basename(brand_logo_path('background'))])) ?>" alt="" aria-hidden="true">
<?php endif; ?>
<div class="app-loader" id="app-loader" role="status" aria-live="polite">
    <div class="app-loader-bar progress progress-sm"><div class="progress-bar progress-bar-indeterminate"></div></div>
    <div class="app-loader-center text-center"><div class="spinner-border text-primary" role="status"></div></div>
</div>
<div class="page page-center">
    <div class="container <?= e($PAGE['container'] ?? 'container-tight') ?> py-4">
        <div class="text-center mb-4">
            <div class="mb-2"><?= brand_mark('lg') ?></div>
            <h1 class="h2 mb-0"><?= e($business) ?></h1>
        </div>
        <?php foreach (flashes() as $f): $type = in_array($f['type'], ['success', 'danger', 'warning', 'info'], true) ? $f['type'] : 'info'; ?>
            <div class="alert alert-<?= $type ?>" role="alert"><?= e($f['message']) ?></div>
        <?php endforeach; ?>
        <?= $content ?>
    </div>
</div>
<script src="<?= e(tabler_url('js/tabler.min.js')) ?>" nonce="<?= e($nonce) ?>"></script>
<script src="<?= e(tabler_url('libs/tom-select/dist/js/tom-select.base.min.js')) ?>" nonce="<?= e($nonce) ?>"></script>
<script src="<?= e(asset('js/app.js')) ?>" nonce="<?= e($nonce) ?>"></script>
</body>
</html>
