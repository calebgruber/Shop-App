<?php
defined('APP_ROOT') || exit;
require_perm('assets.create');
require_once __DIR__ . '/../_lib.php';
require __DIR__ . '/_save.php';

page(['title' => 'New asset type', 'back' => url('assets/types'), 'menu' => 'types']);

if (is_post()) {
    [$data, $errors] = asset_type_form_data();
    if ($errors) {
        fail_back($errors);
    }
    $data['manufacturer_id'] = assets_resolve_manufacturer(str_in('manufacturer_id', 190));
    $id = DB::insert('asset_types', $data);
    audit('asset_type.create', 'asset_type', $id, ['name' => $data['name']]);
    flash('success', 'Asset type created. Now add some assets to it.');
    redirect('assets/types/' . $id);
}

$type = [];
require __DIR__ . '/_form.php';
