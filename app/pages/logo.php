<?php
defined('APP_ROOT') || exit;

/*
 * Public: serves the uploaded business logo (also needed on the sign-in page).
 * Only raster images validated at upload time are ever stored here.
 */
$kind = query('kind', '') === 'background' ? 'background' : 'logo';
$path = brand_logo_path($kind);
if (!$path) {
    abort(404);
}
$mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'gif' => 'image/gif'][pathinfo($path, PATHINFO_EXTENSION)] ?? null;
if (!$mime) {
    abort(404);
}
$etag = '"' . md5(basename($path) . filemtime($path)) . '"';
header_remove('Pragma');
header_remove('Expires');
header_remove('Set-Cookie');
header('Content-Type: ' . $mime);
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; sandbox");
header('Cache-Control: public, max-age=604800');
header('ETag: ' . $etag);
if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
    http_response_code(304);
    exit;
}
header('Content-Length: ' . filesize($path));
readfile($path);
exit;
