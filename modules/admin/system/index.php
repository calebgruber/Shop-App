<?php
defined('APP_ROOT') || exit;
require_perm('admin.settings');
require_once __DIR__ . '/../_lib.php';

/** [file count, total bytes] for a directory tree, skipping dotfiles. */
$dirUsage = function (string $dir): array {
    $files = 0;
    $bytes = 0;
    if (!is_dir($dir)) {
        return [0, 0];
    }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && !str_starts_with($f->getFilename(), '.')) {
            $files++;
            $bytes += $f->getSize();
        }
    }
    return [$files, $bytes];
};
$cacheDir = APP_ROOT . '/storage/cache';

if (is_post()) {
    if (input('action') === 'migration_settings') {
        setting_set('system.auto_migrate', bool_in('auto_migrate') ? null : '0');
        audit('system.migration_settings', null, null, ['automatic' => bool_in('auto_migrate')]);
        flash('success', 'Migration preference saved.');
        redirect('admin/system');
    }
    if (input('action') === 'run_migrations') {
        try {
            $applied = Migrate::run();
            audit('system.migrations', null, null, ['applied' => $applied]);
            flash('success', $applied ? count($applied) . ' database update(s) applied.' : 'Your database is already up to date.');
        } catch (Throwable $e) {
            error_log('Manual database migration failed: ' . $e->getMessage());
            flash('danger', 'The update could not complete. Check the server error log before retrying. Applied updates are preserved.');
        }
        redirect('admin/system');
    }
    if (input('action') !== 'clear_cache') {
        abort(400);
    }
    $deleted = 0;
    $bytes = 0;
    $failed = 0;
    if (is_dir($cacheDir)) {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cacheDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $path = $f->getPathname();
            if ($f->isLink() || ($f->isFile() && !in_array($f->getFilename(), ['.htaccess', '.gitkeep'], true))) {
                $size = $f->isLink() ? 0 : $f->getSize();
                if (@unlink($path)) {
                    $deleted++;
                    $bytes += $size;
                } else {
                    $failed++;
                }
            } elseif ($f->isDir()) {
                @rmdir($path);
            }
        }
    }
    audit('system.clear_cache', null, null, ['files' => $deleted, 'bytes' => $bytes, 'failed' => $failed]);
    flash($failed ? 'warning' : 'success', 'Cache cleared: ' . $deleted . ' file' . ($deleted === 1 ? '' : 's') . ' (' . human_bytes($bytes) . ') removed' . ($failed ? ', ' . $failed . ' could not be deleted' : '') . '.');
    redirect('admin/system');
}

[$cacheFiles, $cacheBytes] = $dirUsage($cacheDir);
page([
    'title'   => 'System',
    'actions' => post_button(url('admin/system'), 'Clear cache', 'trash', 'btn-outline-primary', ['action' => 'clear_cache'], 'Delete ' . $cacheFiles . ' cached file(s)? They are rebuilt automatically when needed.'),
]);

$bytesFromIni = function (string $v): int {
    $v = trim($v);
    $n = (int) $v;
    return match (strtolower(substr($v, -1))) {
        'g' => $n * 1073741824,
        'm' => $n * 1048576,
        'k' => $n * 1024,
        default => $n,
    };
};
$mysql = (string) DB::value('SELECT VERSION()');
$extensions = ['pdo_mysql' => 'Database driver', 'mbstring' => 'Multi-byte strings', 'fileinfo' => 'Upload type detection', 'openssl' => 'Secure random & TLS', 'json' => 'JSON', 'gd' => 'Image processing (optional)', 'intl' => 'Internationalisation (optional)', 'zip' => 'Zip archives (optional)'];
$optional = ['gd', 'intl', 'zip'];
[$upFiles, $upBytes] = $dirUsage(upload_dir());
$paths = [
    'storage'         => APP_ROOT . '/storage',
    'storage/cache'   => $cacheDir,
    'storage/logs'    => APP_ROOT . '/storage/logs',
    'storage/uploads' => upload_dir(),
];
$free = @disk_free_space(APP_ROOT . '/storage');
$totalDisk = @disk_total_space(APP_ROOT . '/storage');
$tables = DB::all(
    'SELECT TABLE_NAME AS name, TABLE_ROWS AS approx, DATA_LENGTH + INDEX_LENGTH AS size
       FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME'
);
$uploadMax = (string) ini_get('upload_max_filesize');
$postMax = (string) ini_get('post_max_size');
$local = tabler_is_local();
$okBadge = fn (bool $ok, string $yes = 'OK', string $no = 'Missing') => $ok ? badge($yes, '#2fb344') : badge($no, '#d63939');
?>
<div class="card mb-3">
    <div class="card-header"><h3 class="card-title"><?= icon('database', 'me-2') ?>Database updates</h3></div>
    <div class="card-body">
        <p class="text-secondary">Back up the database before applying updates. Only migration files shipped with this application can run.</p>
        <?php $pending = Migrate::pending(); $appliedNumbers = Migrate::applied(); ?>
        <div class="table-responsive">
            <table class="table table-sm">
                <thead><tr><th>Migration</th><th>Status</th></tr></thead>
                <tbody><?php foreach (Migrate::files() as $number => $file): ?>
                    <tr><td><?= e(basename($file)) ?></td><td><?= in_array($number, $appliedNumbers, true) ? badge('Applied', '#2fb344') : badge('Pending', '#f59f00') ?></td></tr>
                <?php endforeach; ?></tbody>
            </table>
        </div>
        <?= post_button(url('admin/system'), $pending ? 'Run ' . count($pending) . ' pending update(s)' : 'Check for database updates', 'database', 'btn-primary', ['action' => 'run_migrations'], 'Have you backed up the database? Apply all pending updates now?') ?>
        <form method="post" action="<?= e(url('admin/system')) ?>" class="mt-3">
            <?= csrf_field() ?><input type="hidden" name="action" value="migration_settings">
            <?= form_switch('auto_migrate', 'Automatically apply database updates on page load', (string) setting('system.auto_migrate', '1') === '1') ?>
            <button class="btn btn-outline-secondary" type="submit">Save update preference</button>
        </form>
    </div>
</div>
<div class="row row-deck row-cards mb-3">
    <div class="col-sm-6 col-lg-3"><?= stat_card('App version', 'v' . APP_VERSION, 'package', '#182433') ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('PHP', PHP_VERSION, 'brand-php', '#777bb3') ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('MySQL', preg_replace('/-.*$/', '', $mysql), 'database', '#00758f', '', $mysql) ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('Uploads', human_bytes($upBytes), 'files', '#f59f00', '', $upFiles . ' file' . ($upFiles === 1 ? '' : 's')) ?></div>
</div>
<div class="row row-cards">
    <div class="col-lg-6">
        <div class="card mb-3">
            <div class="card-header"><h3 class="card-title"><?= icon('brand-php', 'me-2') ?>PHP</h3></div>
            <div class="list-group list-group-flush">
                <div class="list-group-item d-flex"><span>Version</span><span class="ms-auto"><?= e(PHP_VERSION) ?> <?= $okBadge(version_compare(PHP_VERSION, '8.1', '>='), 'Supported', 'Too old') ?></span></div>
                <div class="list-group-item d-flex"><span>Server API</span><span class="ms-auto text-secondary"><?= e(PHP_SAPI) ?></span></div>
                <div class="list-group-item d-flex"><span>upload_max_filesize</span><span class="ms-auto"><?= e($uploadMax) ?></span></div>
                <div class="list-group-item d-flex"><span>post_max_size</span><span class="ms-auto"><?= e($postMax) ?>
                    <?php if ($bytesFromIni($postMax) > 0 && $bytesFromIni($postMax) < $bytesFromIni($uploadMax)): ?><span class="text-warning ms-1" title="post_max_size should be larger than upload_max_filesize"><?= icon('alert-triangle') ?></span><?php endif; ?>
                </span></div>
                <div class="list-group-item d-flex"><span>memory_limit</span><span class="ms-auto"><?= e((string) ini_get('memory_limit')) ?></span></div>
                <div class="list-group-item d-flex"><span>max_execution_time</span><span class="ms-auto"><?= e((string) ini_get('max_execution_time')) ?>s</span></div>
                <div class="list-group-item d-flex"><span>Time zone</span><span class="ms-auto"><?= e(date_default_timezone_get()) ?> · <?= e(date('Y-m-d H:i')) ?></span></div>
            </div>
        </div>
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('puzzle', 'me-2') ?>Extensions</h3></div>
            <div class="list-group list-group-flush">
                <?php foreach ($extensions as $ext => $desc): $loaded = extension_loaded($ext); ?>
                    <div class="list-group-item d-flex align-items-center">
                        <div><span class="font-monospace"><?= e($ext) ?></span><div class="small text-secondary"><?= e($desc) ?></div></div>
                        <span class="ms-auto"><?= $loaded ? badge('Loaded', '#2fb344') : (in_array($ext, $optional, true) ? badge('Not loaded', '#868e96') : badge('Missing', '#d63939')) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card mb-3">
            <div class="card-header"><h3 class="card-title"><?= icon('folder', 'me-2') ?>Storage</h3></div>
            <div class="list-group list-group-flush">
                <?php foreach ($paths as $label => $path): ?>
                    <div class="list-group-item d-flex"><span class="font-monospace"><?= e($label) ?></span><span class="ms-auto"><?= is_dir($path) ? $okBadge(is_writable($path), 'Writable', 'Not writable') : badge('Missing', '#d63939') ?></span></div>
                <?php endforeach; ?>
                <div class="list-group-item d-flex"><span>Cache</span><span class="ms-auto"><?= $cacheFiles ?> file<?= $cacheFiles === 1 ? '' : 's' ?> · <?= e(human_bytes($cacheBytes)) ?></span></div>
                <?php if ($free !== false && $totalDisk): $usedPct = (int) round(100 - $free / $totalDisk * 100); ?>
                    <div class="list-group-item">
                        <div class="d-flex mb-1"><span>Disk</span><span class="ms-auto text-secondary"><?= e(human_bytes((int) $free)) ?> free of <?= e(human_bytes((int) $totalDisk)) ?></span></div>
                        <div class="progress progress-sm"><div class="progress-bar <?= $usedPct > 90 ? 'bg-danger' : ($usedPct > 75 ? 'bg-warning' : 'bg-primary') ?>" style="width:<?= $usedPct ?>%"></div></div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="card mb-3">
            <div class="card-header"><h3 class="card-title"><?= icon('brand-tabler', 'me-2') ?>Front-end</h3></div>
            <div class="list-group list-group-flush">
                <div class="list-group-item d-flex"><span>Tabler assets</span><span class="ms-auto"><?= $local ? badge('Local copy', '#2fb344') : badge('CDN', '#4299e1') ?></span></div>
                <div class="list-group-item d-flex"><span>Tabler version</span><span class="ms-auto"><?= e((string) config('tabler.version', '1.7.5')) ?></span></div>
                <div class="list-group-item d-flex"><span>Source setting</span><span class="ms-auto font-monospace"><?= e((string) config('tabler.source', 'auto')) ?></span></div>
                <div class="list-group-item d-flex"><span>HTTPS</span><span class="ms-auto"><?= is_https() ? badge('Yes', '#2fb344') : badge('No', '#f59f00') ?></span></div>
            </div>
        </div>
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('database', 'me-2') ?>Database tables</h3></div>
            <div class="table-responsive" style="max-height:24rem">
                <table class="table table-sm table-vcenter card-table">
                    <thead class="sticky-top"><tr><th>Table</th><th class="text-end">Rows</th><th class="text-end">Size</th></tr></thead>
                    <tbody>
                    <?php foreach ($tables as $t):
                        // information_schema row counts are estimates for InnoDB; count exactly (tables are small and names come from the schema).
                        $rows = preg_match('/^[A-Za-z0-9_]+$/', $t['name']) ? (int) DB::value('SELECT COUNT(*) FROM `' . $t['name'] . '`') : (int) $t['approx'];
                    ?>
                        <tr><td class="font-monospace"><?= e($t['name']) ?></td><td class="text-end"><?= number_format($rows) ?></td><td class="text-end text-secondary"><?= e(human_bytes((int) $t['size'])) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
