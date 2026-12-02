<?php
/**
 * /files/<id>  – download (permission checked against the owning entity)
 * POST /files  – action=upload|delete
 */
defined('APP_ROOT') || exit;

$perms = file_entity_permissions();
$safeReturn = function (): array {
    $r = str_in('return', 255);
    if (!preg_match('#^[a-z0-9][a-z0-9/\-]*$#', $r)) {
        return [''];
    }
    $tab = str_in('return_tab', 40);
    return [$r, preg_match('#^[a-z0-9_\-]+$#', $tab) ? ['tab' => $tab] : []];
};

if (is_post()) {
    $action = enum_in('action', ['upload', 'delete']);
    if ($action === 'upload') {
        $type = str_in('entity_type', 60);
        $eid = (int) id_in('entity_id');
        if (!isset($perms[$type]) || $eid <= 0) {
            abort(400);
        }
        [$saved, $errors] = handle_upload($type, $eid);
        if ($saved) {
            flash('success', $saved . ' file' . ($saved === 1 ? '' : 's') . ' uploaded.');
        }
        foreach ($errors as $err) {
            flash('danger', $err);
        }
        redirect(...$safeReturn());
    }
    if ($action === 'delete') {
        $file = DB::one('SELECT * FROM files WHERE id = :id', ['id' => (int) id_in('id')]);
        if (!$file) {
            abort(404);
        }
        if (!can($perms[$file['entity_type']][1] ?? 'admin.access')) {
            abort(403);
        }
        $path = upload_dir() . '/' . basename($file['stored_name']);
        if (is_file($path)) {
            unlink($path);
        }
        DB::delete('files', ['id' => (int) $file['id']]);
        audit('file.delete', $file['entity_type'], (int) $file['entity_id'], ['name' => $file['original_name']]);
        flash('success', 'File deleted.');
        redirect(...$safeReturn());
    }
    abort(400);
}

$fileId = $id ?? null;
if (!$fileId) {
    abort(404);
}
$file = DB::one('SELECT * FROM files WHERE id = :id', ['id' => (int) $fileId]);
if (!$file || !can($perms[$file['entity_type']][0] ?? 'admin.access')) {
    abort(404);
}
$path = upload_dir() . '/' . basename($file['stored_name']);
if (!is_file($path)) {
    abort(404, 'The file is missing from storage.');
}

page(['layout' => false]);
while (ob_get_level() > 0) {
    ob_end_clean();
}
$inline = preg_match('#^(image/(png|jpeg|gif|webp)|application/pdf|text/plain)$#', $file['mime']) === 1;
$name = str_replace(['"', "\r", "\n"], '', $file['original_name']);
header('Content-Type: ' . ($inline ? $file['mime'] : 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode($file['original_name']));
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
header('Cache-Control: private, max-age=300');
readfile($path);
exit;
