<?php
defined('APP_ROOT') || exit;
require_perm('assets.edit');
require_once __DIR__ . '/../_lib.php';
require __DIR__ . '/_save.php';

$asset = DB::one('SELECT * FROM assets WHERE id = ? AND deleted_at IS NULL', [route_id()]) ?? abort(404);
$type = DB::one('SELECT * FROM asset_types WHERE id = ?', [$asset['asset_type_id']]);
page(['title' => 'Edit ' . $asset['tag'], 'pretitle' => $type['name'] ?? 'Asset', 'back' => url('assets/items/' . $asset['id'])]);

if (is_post()) {
    $errors = DB::transaction(function () use ($asset) {
        assets_lock_identifiers();
        $current = DB::one('SELECT * FROM assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE', [$asset['id']]) ?? abort(404);
        [$data, $errors] = asset_form_data($current);
        if (!$errors) {
            DB::update('assets', $data, ['id' => $asset['id']]);
            audit('asset.update', 'asset', (int) $asset['id'], ['changed' => assets_changed($data, $current)]);
        }
        return $errors;
    });
    if ($errors) {
        fail_back($errors);
    }
    flash('success', 'Asset saved.');
    redirect('assets/items/' . $asset['id']);
}

require __DIR__ . '/_form.php';
