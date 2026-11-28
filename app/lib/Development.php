<?php
/**
 * Filesystem-only development marker. Keep this file old-PHP-compatible:
 * index.php also uses it before checking the server requirements.
 */
defined('APP_ROOT') || exit;

class Development
{
    public static function flagPath()
    {
        return APP_ROOT . '/storage/development.flag';
    }

    public static function enabled()
    {
        $path = self::flagPath();
        clearstatcache(true, $path);
        return is_file($path) && !is_link($path);
    }

    public static function bodyClass()
    {
        return self::enabled() ? ' development-site' : '';
    }

    public static function banner()
    {
        if (!self::enabled()) {
            return '';
        }
        return '<div class="development-banner d-print-none" role="note" aria-label="Development site"><span class="development-banner-label">'
            . '<svg xmlns="http://www.w3.org/2000/svg" class="icon" width="20" height="20" viewBox="0 0 24 24"'
            . ' fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            . '<path d="M12 9v4m0 4h.01M10.3 3.9L1.8 18.1a2 2 0 0 0 1.7 2.9h17a2 2 0 0 0 1.7-2.9L13.7 3.9a2 2 0 0 0-3.4 0z"/>'
            . '</svg><strong>Development site</strong></span></div>';
    }

    public static function fallbackStyles()
    {
        if (!self::enabled()) {
            return '';
        }
        // Boot failures cannot rely on Tabler, asset URLs, or application helpers.
        return '<style>body.development-site{padding-top:2.75rem!important}'
            . 'body.development-site::after{content:"";position:fixed;inset:0;border:4px solid transparent;'
            . 'border-image:repeating-linear-gradient(45deg,#facc15 0,#facc15 6px,#111827 6px,#111827 12px) 4;'
            . 'pointer-events:none;z-index:10000}'
            . '.development-site .development-banner{position:fixed;top:0;left:0;right:0;z-index:10001;'
            . 'display:flex;align-items:center;justify-content:center;gap:.5rem;min-height:2.5rem;'
            . 'background:repeating-linear-gradient(45deg,#facc15 0,#facc15 10px,#111827 10px,#111827 20px);'
            . 'color:#111827;font:600 .875rem system-ui,sans-serif;'
            . 'border-bottom:4px solid transparent;border-image:repeating-linear-gradient(45deg,#facc15 0,'
            . '#facc15 6px,#111827 6px,#111827 12px) 4}'
            . '.development-site .development-banner-label{display:inline-flex;align-items:center;gap:.5rem;'
            . 'padding:.125rem .5rem;background:#facc15;border-radius:2px}'
            . '@media print{body.development-site::after,.development-site .development-banner{display:none!important}'
            . 'body.development-site{padding-top:0!important}}</style>';
    }

    public static function setEnabled($enabled)
    {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('Development mode can only be changed from the CLI.');
        }
        $path = self::flagPath();
        $directory = dirname($path);
        if (!is_dir($directory) || !is_writable($directory)) {
            throw new RuntimeException('The CLI user needs write permission on the storage directory.');
        }
        if (is_link($path)) {
            throw new RuntimeException('Refusing to change a symlinked development flag.');
        }
        if (!$enabled) {
            if (file_exists($path) && !@unlink($path)) {
                throw new RuntimeException('Could not remove the development flag.');
            }
            clearstatcache(true, $path);
            return;
        }
        $temporary = $path . '.new.' . uniqid('', true);
        $oldUmask = umask(0077);
        $handle = @fopen($temporary, 'x');
        umask($oldUmask);
        if (!$handle) {
            throw new RuntimeException('Could not create a development flag in storage.');
        }
        $written = fwrite($handle, "development\n");
        $flushed = fflush($handle);
        fclose($handle);
        if ($written !== strlen("development\n") || !$flushed || !@chmod($temporary, 0600) || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Could not atomically write the development flag.');
        }
        clearstatcache(true, $path);
    }
}
