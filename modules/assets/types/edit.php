<?php
defined('APP_ROOT') || exit;
require_perm('assets.edit');
require_once __DIR__ . '/../_lib.php';
require __DIR__ . '/_save.php';

$type = DB::one('SELECT * FROM asset_types WHERE id = ?', [route_id()]) ?? abort(404);
page(['title' => 'Edit ' . $type['name'], 'back' => url('assets/types/' . $type['id'])]);

if (is_post()) {
    [$data, $errors] = asset_type_form_data();
    if ($errors) {
        fail_back($errors);
    }
    $data['manufacturer_id'] = assets_resolve_manufacturer(str_in('manufacturer_id', 190));
    DB::update('asset_types', $data, ['id' => $type['id']]);
    $changed = assets_changed($data, $type);
    audit('asset_type.update', 'asset_type', (int) $type['id'], ['changed' => $changed]);
    flash('success', 'Asset type saved.');
    redirect('assets/types/' . $type['id']);
}

require __DIR__ . '/_form.php';
