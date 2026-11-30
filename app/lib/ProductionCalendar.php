<?php
/**
 * Uploaded "production calendar" document (PDF or image) shown on the dashboard.
 * Files are stored under upload_dir()/branding with a random name and only ever
 * served to signed-in users through the dashboard (/?production_calendar=1).
 */
declare(strict_types=1);

defined('APP_ROOT') || exit;

final class ProductionCalendar
{
    public const SETTING = 'dashboard.production_calendar_file';
    public const MAX_BYTES = 10 * 1024 * 1024;
    /** finfo MIME => stored extension */
    public const TYPES = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public static function dir(): string
    {
        return upload_dir() . '/branding';
    }

    /** Only names this class generated are accepted, so the setting can never point elsewhere. */
    public static function validName(string $name): bool
    {
        return preg_match('/^production-calendar-[a-f0-9]{16}\.(pdf|png|jpg|webp)$/', $name) === 1;
    }

    public static function path(): ?string
    {
        $file = APP_INSTALLED ? (string) setting(self::SETTING, '') : '';
        if (!self::validName($file)) {
            return null;
        }
        $path = self::dir() . '/' . $file;
        return is_file($path) ? $path : null;
    }

    public static function mime(string $path): ?string
    {
        $ext = pathinfo($path, PATHINFO_EXTENSION);
        return array_search($ext, self::TYPES, true) ?: null;
    }

    public static function isPdf(string $path): bool
    {
        return self::mime($path) === 'application/pdf';
    }

    /**
     * Validate an uploaded file array. Returns [extension, null] or [null, error].
     * @param array<string, mixed>|null $file entry from $_FILES
     */
    public static function validate(?array $file, bool $requireUploaded = true): array
    {
        if (is_array($file) && in_array($file['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return [null, 'The file must be 10 MB or smaller.'];
        }
        if (!is_array($file) || !is_string($file['tmp_name'] ?? null) || ($file['error'] ?? 1) !== UPLOAD_ERR_OK
            || ($requireUploaded && !is_uploaded_file($file['tmp_name']))) {
            return [null, 'Please choose a PDF or image to upload.'];
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > self::MAX_BYTES || filesize($file['tmp_name']) > self::MAX_BYTES) {
            return [null, 'The file must be 10 MB or smaller.'];
        }
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        $ext = self::TYPES[$mime] ?? null;
        if (!$ext) {
            return [null, 'Upload a PDF, PNG, JPG or WebP file.'];
        }
        if ($ext !== 'pdf' && !@getimagesize($file['tmp_name'])) {
            return [null, 'The image could not be read.'];
        }
        return [$ext, null];
    }

    /** Store a validated upload and return the generated file name. */
    public static function store(string $tmp, string $ext): string
    {
        $dir = self::dir();
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new RuntimeException('Could not create ' . $dir);
        }
        $name = 'production-calendar-' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (!move_uploaded_file($tmp, $dir . '/' . $name)) {
            throw new RuntimeException('Could not store the production calendar.');
        }
        @chmod($dir . '/' . $name, 0640);
        return $name;
    }

    /** Response headers for serving the stored file inline. */
    public static function headers(string $path): array
    {
        $mime = self::mime($path) ?? 'application/octet-stream';
        $name = 'production-calendar.' . pathinfo($path, PATHINFO_EXTENSION);
        return [
            'Content-Type: ' . $mime,
            'Content-Disposition: inline; filename="' . $name . '"',
            'X-Content-Type-Options: nosniff',
            // Chromium refuses to render PDFs inside a sandboxed document, so only images are sandboxed.
            'Content-Security-Policy: ' . ($mime === 'application/pdf'
                ? "default-src 'none'; frame-ancestors 'self'"
                : "default-src 'none'; frame-ancestors 'self'; sandbox"),
            'Cache-Control: private, max-age=300',
            'Content-Length: ' . filesize($path),
        ];
    }

    /** Stream the file to an authenticated user and stop. */
    public static function serve(): never
    {
        $path = self::path();
        if (!$path || !self::mime($path)) {
            abort(404);
        }
        page(['layout' => false]);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header_remove('Pragma');
        header_remove('Expires');
        foreach (self::headers($path) as $header) {
            header($header);
        }
        readfile($path);
        exit;
    }
}
