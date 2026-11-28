<?php
defined('APP_ROOT') || exit;
require_perm('assets.edit');
require_once __DIR__ . '/../_lib.php';
require __DIR__ . '/_save.php';

$type = DB::one('SELECT * FROM asset_types WHERE id = ?', [route_id()]) ?? abort(404);
page(['title' => 'Edit ' . $type['name'], 'pretitle' => assets_product_code($type, assets_category_path_map()), 'back' => url('assets/types/' . $type['id'])]);

if (is_post()) {
    $errors = DB::transaction(function () use ($type) {
        assets_lock_identifiers();
        $current = DB::one('SELECT * FROM asset_types WHERE id = ? FOR UPDATE', [$type['id']]) ?? abort(404);
        [$data, $errors] = asset_type_form_data($current);
        if (!$errors) {
            $data['manufacturer_id'] = assets_resolve_manufacturer(str_in('manufacturer_id', 190));
            DB::update('asset_types', $data, ['id' => $type['id']]);
            audit('asset_type.update', 'asset_type', (int) $type['id'], ['changed' => assets_changed($data, $current)]);
        }
        return $errors;
    });
    if ($errors) {
        fail_back($errors);
    }
    flash('success', 'Product saved.');
    redirect('assets/types/' . $type['id']);
}

require __DIR__ . '/_form.php';
