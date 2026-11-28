<?php
defined('APP_ROOT') || exit;

/**
 * File attachments stored OUTSIDE the web root path (storage/uploads, denied by
 * .htaccess) under random names, and streamed back through /files/<id> after a
 * permission check.
 *
 * entity_type => permission needed to view / upload
 */
function file_entity_permissions(): array
{
    return [
        'project'     => ['projects.view', 'projects.edit'],
        'asset_type'  => ['assets.view', 'assets.edit'],
        'asset'       => ['assets.view', 'assets.edit'],
        'maintenance' => ['maintenance.view', 'maintenance.edit'],
        'client'      => ['projects.view', 'clients.manage'],
        'location'    => ['projects.view', 'locations.manage'],
        'training'    => ['people.view', 'training.manage'],
        'cms'         => ['cms.view', 'cms.edit'],
    ];
}

function upload_dir(): string
{
    return APP_ROOT . '/storage/uploads';
}

/** Handle $_FILES[$field] (single or multiple). Returns [savedCount, errors[]] */
function handle_upload(string $entityType, int $entityId, string $field = 'files'): array
{
    $perms = file_entity_permissions()[$entityType] ?? null;
    if (!$perms || !can($perms[1])) {
        abort(403);
    }
    if (empty($_FILES[$field])) {
        return [0, ['No file received.']];
    }
    $f = $_FILES[$field];
    $list = [];
    if (is_array($f['name'])) {
        foreach ($f['name'] as $i => $n) {
            $list[] = ['name' => $n, 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
        }
    } else {
        $list[] = $f;
    }
    $maxBytes = (int) config('uploads.max_bytes', 20 * 1024 * 1024);
    $allowedExt = array_map('strtolower', (array) config('uploads.extensions', []));
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $saved = 0;
    $errors = [];
    foreach ($list as $file) {
        $name = basename((string) $file['name']);
        if ((int) $file['error'] === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ((int) $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            $errors[] = "$name: upload failed.";
            continue;
        }
        if ((int) $file['size'] > $maxBytes) {
            $errors[] = "$name: file is too large.";
            continue;
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) {
            $errors[] = "$name: .$ext files are not allowed.";
            continue;
        }
        $mime = $finfo->file($file['tmp_name']) ?: 'application/octet-stream';
        if (preg_match('#(php|x-httpd|javascript|html|x-sh|x-executable)#i', $mime)) {
            $errors[] = "$name: file type not allowed.";
            continue;
        }
        $stored = bin2hex(random_bytes(20)) . '.bin';
        if (!move_uploaded_file($file['tmp_name'], upload_dir() . '/' . $stored)) {
            $errors[] = "$name: could not be saved.";
            continue;
        }
        $clean = mb_substr(preg_replace('/[^\pL\pN ._()-]/u', '_', $name) ?: 'file', 0, 200);
        $id = DB::insert('files', [
            'entity_type'   => $entityType,
            'entity_id'     => $entityId,
            'original_name' => $clean,
            'stored_name'   => $stored,
            'mime'          => mb_substr($mime, 0, 120),
            'size'          => (int) $file['size'],
            'uploaded_by'   => auth_id(),
        ]);
        audit('file.upload', $entityType, $entityId, ['file_id' => $id, 'name' => $clean]);
        $saved++;
    }
    return [$saved, $errors];
}

function files_for(string $entityType, int $entityId): array
{
    return DB::all(
        'SELECT f.*, u.first_name, u.last_name FROM files f LEFT JOIN users u ON u.id = f.uploaded_by
          WHERE f.entity_type = :t AND f.entity_id = :id ORDER BY f.created_at DESC',
        ['t' => $entityType, 'id' => $entityId]
    );
}

function human_bytes(int $bytes): string
{
    $u = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    $b = (float) $bytes;
    while ($b >= 1024 && $i < 3) {
        $b /= 1024;
        $i++;
    }
    return round($b, 1) . ' ' . $u[$i];
}

function file_icon(string $mime): string
{
    return match (true) {
        str_starts_with($mime, 'image/') => 'photo',
        $mime === 'application/pdf'      => 'file-type-pdf',
        str_contains($mime, 'sheet') || str_contains($mime, 'excel') || $mime === 'text/csv' => 'file-spreadsheet',
        str_contains($mime, 'word')      => 'file-type-doc',
        str_contains($mime, 'zip')       => 'file-zip',
        default                          => 'file',
    };
}

/** Standard files card: upload form + list. Handles POST via app/pages/files.php */
function files_panel(string $entityType, int $entityId): string
{
    ob_start();
    require APP_ROOT . '/app/views/partials/files.php';
    return (string) ob_get_clean();
}
