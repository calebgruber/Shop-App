<?php
defined('APP_ROOT') || exit;
require_perm('assets.create');
require_once __DIR__ . '/../_lib.php';
require __DIR__ . '/_save.php';

page(['title' => 'New product / model', 'back' => url('assets/types'), 'menu' => 'types']);

if (is_post()) {
    [$data, $errors] = asset_type_form_data();
    if ($errors) {
        fail_back($errors);
    }
    try {
    $id = DB::transaction(function () use ($data) {
        assets_lock_identifiers();
        if ($data['category_id'] && !DB::value('SELECT 1 FROM asset_categories WHERE id=?', [$data['category_id']])) {
            throw new DomainException('The category was deleted. Reload and select another category.');
        }
        $data['manufacturer_id'] = assets_resolve_manufacturer(str_in('manufacturer_id', 190));
        $id = DB::insert('asset_types', $data);
        audit('asset_type.create', 'asset_type', $id, ['name' => $data['name']]);
        return $id;
    });
    } catch (DomainException $ex) {
        fail_back(['category_id' => $ex->getMessage()]);
    }
    flash('success', 'Product created. Now add stock to it.');
    redirect('assets/types/' . $id);
}

$type = [];
require __DIR__ . '/_form.php';
