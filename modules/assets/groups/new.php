<?php
defined('APP_ROOT') || exit;
require_perm('assets.create');
require_once __DIR__ . '/../_lib.php';
require __DIR__ . '/_save.php';

page(['title' => 'New package', 'back' => url('assets/groups'), 'menu' => 'groups']);

if (is_post()) {
    [$data, $errors] = asset_group_form_data();
    if ($errors) {
        fail_back($errors);
    }
    $id = DB::insert('asset_groups', $data + ['created_by' => auth_id()]);
    audit('asset_group.create', 'asset_group', $id, ['name' => $data['name']]);
    flash('success', 'Package created – now add products or tagged stock.');
    redirect('assets/groups/' . $id);
}

$group = [];
require __DIR__ . '/_form.php';
