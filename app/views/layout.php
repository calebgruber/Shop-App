<?php
/** @var string $content */
defined('APP_ROOT') || exit;

$PAGE = $GLOBALS['APP_PAGE'];
$route = $GLOBALS['APP_ROUTE'] ?? [];
$user = auth_user();
$currentModule = $route['module'] ?? null;
$mod = $currentModule ? module($currentModule) : null;
$moduleColors = (string) setting('appearance.module_colors', '1') === '1';
$color = $mod && $moduleColors ? $mod['color'] : hex_color((string) setting('appearance.primary', '#066fd1'));
$title = $PAGE['title'] ?? ($mod['label'] ?? 'Dashboard');
$business = (string) setting('business.name', 'RMS');
$theme = in_array($user['theme'] ?? 'auto', ['light', 'dark', 'auto'], true) ? ($user['theme'] ?? 'auto') : 'auto';
$libs = array_unique(array_merge(['tom-select', 'vanilla-calendar-pro', 'sortablejs', 'coloris'], $PAGE['libs'] ?? []));
$activeMenu = $PAGE['menu'] ?? ($route['page'] ?? '');
$nonce = csp_nonce();
$fonts = (string) setting('appearance.font', 'sans-serif');
$navStyle = (string) setting('appearance.navbar', 'light');
try {
    [$liveCursor, $liveOpCursor] = live_cursors();
} catch (Throwable) {
    [$liveCursor, $liveOpCursor] = [0, 0];
}
?><!doctype html>
<html lang="en" data-bs-theme="<?= e($theme === 'dark' ? 'dark' : 'light') ?>" data-theme-pref="<?= e($theme) ?>" data-bs-theme-font="<?= e($fonts) ?>"<?= theme_attrs() ?> style="--tblr-primary: <?= e($color) ?>; --tblr-primary-rgb: <?= e(hex_rgb($color)) ?>; --module-color: <?= e($color) ?>;">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
    <meta name="base-url" content="<?= e(base_path()) ?>">
    <title><?= e($title) ?> · <?= e($business) ?></title>
    <link rel="icon" href="<?= e(url('assets/img/favicon.svg')) ?>" type="image/svg+xml">
    <script nonce="<?= e($nonce) ?>">
        (function () {
            var pref = document.documentElement.getAttribute('data-theme-pref');
            if (pref === 'auto' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
                document.documentElement.setAttribute('data-bs-theme', 'dark');
            }
        })();
    </script>
    <link rel="stylesheet" href="<?= e(tabler_url('css/tabler.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(tabler_url('css/tabler-themes.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(tabler_url('libs/tom-select/dist/css/tom-select.bootstrap5.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(tabler_url('css/tabler-vendors.min.css')) ?>">
    <link rel="stylesheet" href="<?= e(tabler_icons_url()) ?>">
    <link rel="stylesheet" href="<?= e(tabler_url('libs/@melloware/coloris/dist/coloris.min.css')) ?>">
    <?php if (in_array('dropzone', $libs, true)): ?>
        <link rel="stylesheet" href="<?= e(tabler_url('libs/dropzone/dist/dropzone.css')) ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
</head>
<body class="<?= $currentModule ? 'module-' . e($currentModule) : 'module-home' ?><?= Development::bodyClass() ?>">
<?= Development::banner() ?>

<!-- Page loader: shown until everything has loaded, and again while navigating -->
<div class="app-loader" id="app-loader" role="status" aria-live="polite">
    <div class="app-loader-bar progress progress-sm"><div class="progress-bar progress-bar-indeterminate"></div></div>
    <div class="app-loader-center text-center">
        <div class="spinner-border text-primary" role="status"></div>
        <div class="text-secondary mt-2 small">Loading…</div>
    </div>
</div>

<div class="page">
    <!-- Top bar: brand + the colour-coded core modules -->
    <header class="navbar navbar-expand-md d-print-none app-topbar<?= $moduleColors ? '' : ' app-neutral-modules' ?>" <?= $navStyle === 'dark' ? 'data-bs-theme="dark"' : '' ?>>
        <div class="container-xl">
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbar-modules" aria-controls="navbar-modules" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="navbar-brand navbar-brand-autodark d-none-navbar-horizontal pe-0 pe-md-3">
                <a href="<?= e(url()) ?>" class="d-flex align-items-center text-reset text-decoration-none" aria-label="<?= e($business) ?> home">
                    <?= brand_mark('sm', brand_logo_path() ? '' : 'me-2') ?>
                    <?php if (!brand_logo_path()): ?><span class="fw-bold"><?= e($business) ?></span><?php endif; ?>
                </a>
            </div>
            <div class="navbar-nav flex-row app-nav-actions align-items-center">
                <button type="button" class="btn btn-icon btn-ghost-secondary" id="app-search-toggle" aria-label="Open search" aria-controls="app-nav-search" aria-expanded="false"><?= icon('search', 'icon') ?></button>
                <?php if (can('admin.access')): ?>
                    <a href="<?= e(url('admin')) ?>" class="nav-link px-2<?= $currentModule === 'admin' ? ' active' : '' ?>" title="Administration" aria-label="Administration"><?= icon('settings', 'icon') ?></a>
                <?php endif; ?>
                <div class="nav-item d-none d-md-flex me-2">
                    <a href="#" class="nav-link px-0" data-theme-toggle title="Toggle dark mode"><?= icon('moon', 'icon') ?></a>
                </div>
                <div class="nav-item dropdown">
                    <a href="#" class="nav-link d-flex lh-1 text-reset p-0" data-bs-toggle="dropdown" aria-label="Open user menu">
                        <?= avatar($user) ?>
                        <div class="d-none d-xxl-block ps-2">
                            <div><?= e(full_name($user)) ?></div>
                            <div class="mt-1 small text-secondary"><?= e($user['role_name'] ?? 'No role') ?></div>
                        </div>
                    </a>
                    <div class="dropdown-menu dropdown-menu-end dropdown-menu-arrow">
                        <a href="<?= e(url('account')) ?>" class="dropdown-item"><?= icon('user-circle', 'dropdown-item-icon') ?> My account</a>
                        <div class="dropdown-divider"></div>
                        <form method="post" action="<?= e(url('logout')) ?>" class="m-0">
                            <?= csrf_field() ?>
                            <button type="submit" class="dropdown-item"><?= icon('logout', 'dropdown-item-icon') ?> Sign out</button>
                        </form>
                    </div>
                </div>
            </div>
            <form action="<?= e(url('search')) ?>" method="get" class="app-nav-search" id="app-nav-search" role="search" hidden>
                <div class="input-icon">
                    <span class="input-icon-addon"><?= icon('search') ?></span>
                    <input type="search" id="app-global-search" name="q" class="form-control" placeholder="Search or scan barcode…" aria-label="Search or scan barcode (Command or Control K)" aria-keyshortcuts="Meta+k Control+k /" value="<?= e(query('q', '')) ?>">
                    <button type="button" class="btn btn-icon btn-ghost-secondary app-search-close" id="app-search-close" aria-label="Close search"><?= icon('x', 'icon') ?></button>
                </div>
            </form>
            <div class="collapse navbar-collapse app-module-row" id="navbar-modules">
                <ul class="navbar-nav app-modules">
                    <li class="nav-item <?= $currentModule === null && ($route['parts'][0] ?? 'home') === 'home' ? 'active' : '' ?>">
                        <a class="nav-link" href="<?= e(url()) ?>">
                            <span class="nav-link-icon"><?= icon('home', 'icon') ?></span>
                            <span class="nav-link-title">Home</span>
                        </a>
                    </li>
                    <?php foreach (visible_modules() as $m): ?>
                        <?php if ($m['key'] === 'admin') { continue; } ?>
                        <li class="nav-item <?= $currentModule === $m['key'] ? 'active' : '' ?>" style="--mc: <?= e($moduleColors ? $m['color'] : $color) ?>">
                            <a class="nav-link app-module-link" href="<?= e(url($m['key'])) ?>">
                                <span class="nav-link-icon app-module-icon"><?= icon($m['icon'], 'icon') ?></span>
                                <span class="nav-link-title"><?= e($m['label']) ?></span>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </div>
    </header>

    <?php if ($mod): $menu = module_menu($mod['key']); ?>
        <!-- Module sub-menu -->
        <header class="navbar-expand-md d-print-none app-submenu">
            <div class="navbar">
                <div class="container-xl">
                    <ul class="navbar-nav flex-row flex-wrap">
                        <?php foreach ($menu as $item):
                            $isActive = $item['path'] === $activeMenu; ?>
                            <li class="nav-item <?= $isActive ? 'active' : '' ?>">
                                <a class="nav-link" href="<?= e(url($mod['key'] . ($item['path'] !== '' ? '/' . $item['path'] : ''))) ?>">
                                    <span class="nav-link-icon"><?= icon($item['icon'] ?? 'point', 'icon') ?></span>
                                    <span class="nav-link-title"><?= e($item['label']) ?></span>
                                </a>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </header>
    <?php endif; ?>

    <div class="page-wrapper">
        <?php if (($PAGE['header'] ?? true) !== false): ?>
            <div class="page-header d-print-none">
                <div class="container-xl">
                    <div class="row g-2 align-items-center">
                        <div class="col">
                            <div class="page-pretitle app-pretitle">
                                <?php if (!empty($PAGE['back'])): ?>
                                    <a href="<?= e($PAGE['back']) ?>" class="text-reset me-1"><?= icon('arrow-left') ?></a>
                                <?php endif; ?>
                                <?= e($PAGE['pretitle'] ?? ($mod['label'] ?? $business)) ?>
                            </div>
                            <h2 class="page-title"><?= $PAGE['title_html'] ?? e($title) ?></h2>
                            <?php if (!empty($PAGE['subtitle'])): ?>
                                <div class="text-secondary mt-1"><?= e($PAGE['subtitle']) ?></div>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($PAGE['actions'])): ?>
                            <div class="col-auto ms-auto d-print-none">
                                <div class="btn-list"><?= $PAGE['actions'] ?></div>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endif; ?>

        <div class="page-body">
            <div class="container-xl">
                <?php $flashes = flashes(); if ($flashes): ?>
                <div class="flash-stack d-print-none" aria-live="polite">
                <?php foreach ($flashes as $f): $type = in_array($f['type'], ['success', 'danger', 'warning', 'info'], true) ? $f['type'] : 'info'; ?>
                    <div class="alert alert-<?= $type ?> alert-dismissible flash-message fade show" role="<?= $type === 'danger' ? 'alert' : 'status' ?>" data-flash="<?= $type ?>">
                        <div class="alert-icon"><?= icon(['success' => 'circle-check', 'danger' => 'alert-circle', 'warning' => 'alert-triangle', 'info' => 'info-circle'][$type], 'icon alert-icon') ?></div>
                        <div><?= e($f['message']) ?></div>
                        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Dismiss"></button>
                    </div>
                <?php endforeach; ?>
                </div>
                <?php endif; ?>
                <?= $content ?>
            </div>
        </div>

        <footer class="footer footer-transparent d-print-none">
            <div class="container-xl">
                <div class="row text-center align-items-center flex-row-reverse">
                    <div class="col-lg-auto ms-lg-auto small text-secondary">
                        <?= e((string) setting('appearance.footer', 'Shop inventory & shows')) ?>
                    </div>
                    <div class="col-12 col-lg-auto mt-3 mt-lg-0 small text-secondary">
                        &copy; <?= date('Y') ?> <?= e($business) ?>
                    </div>
                </div>
            </div>
        </footer>
    </div>
</div>

<script type="application/json" id="app-live-config" nonce="<?= e($nonce) ?>"><?= json_encode([
    'url'    => url('live'),
    'login'  => url('login'),
    'base'   => base_path(),
    'module' => $currentModule,
    'page'   => $route['page'] ?? (($route['parts'][0] ?? 'home') ?: 'home'),
    'ids'    => array_values(array_map('intval', $route['ids'] ?? [])),
    'user'   => (int) ($user['id'] ?? 0),
    'reload' => ($PAGE['live'] ?? true) !== false,
    'cursor' => $liveCursor,
    'op_cursor' => $liveOpCursor,
], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="<?= e(tabler_url('js/tabler.min.js')) ?>" nonce="<?= e($nonce) ?>"></script>
<script src="<?= e(tabler_url('libs/tom-select/dist/js/tom-select.base.min.js')) ?>" nonce="<?= e($nonce) ?>"></script>
<script src="<?= e(tabler_url('libs/vanilla-calendar-pro/index.js')) ?>" nonce="<?= e($nonce) ?>"></script>
<script src="<?= e(tabler_url('libs/sortablejs/Sortable.min.js')) ?>" nonce="<?= e($nonce) ?>"></script>
<script src="<?= e(tabler_url('libs/@melloware/coloris/dist/umd/coloris.min.js')) ?>" nonce="<?= e($nonce) ?>"></script>
<?php if (in_array('apexcharts', $libs, true)): ?>
    <script src="<?= e(tabler_url('libs/apexcharts/dist/apexcharts.min.js')) ?>" nonce="<?= e($nonce) ?>"></script>
<?php endif; ?>
<?php if (in_array('fullcalendar', $libs, true)): ?>
    <script src="<?= e(tabler_url('libs/fullcalendar/index.global.min.js')) ?>" nonce="<?= e($nonce) ?>"></script>
<?php endif; ?>
<?php if (in_array('hugerte', $libs, true)): ?>
    <script src="<?= e(tabler_url('libs/hugerte/hugerte.min.js')) ?>" nonce="<?= e($nonce) ?>"></script>
<?php endif; ?>
<?php if (in_array('dropzone', $libs, true)): ?>
    <script src="<?= e(tabler_url('libs/dropzone/dist/dropzone-min.js')) ?>" nonce="<?= e($nonce) ?>"></script>
<?php endif; ?>
<script src="<?= e(asset('js/app.js')) ?>" nonce="<?= e($nonce) ?>"></script>
<?php foreach ($PAGE['scripts'] ?? [] as $script): ?>
    <script nonce="<?= e($nonce) ?>"><?= $script ?></script>
<?php endforeach; ?>
</body>
</html>
