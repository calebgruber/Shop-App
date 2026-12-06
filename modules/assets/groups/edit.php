<?php
defined('APP_ROOT') || exit;
require_perm('assets.edit');
require_once __DIR__ . '/../_lib.php';
require __DIR__ . '/_save.php';

$group = DB::one('SELECT * FROM asset_groups WHERE id = ?', [route_id()]) ?? abort(404);
page(['title' => 'Edit ' . $group['name'], 'back' => url('assets/groups/' . $group['id']), 'menu' => 'groups']);

if (is_post()) {
    [$data, $errors] = asset_group_form_data((int) $group['id']);
    if ($errors) {
        fail_back($errors);
    }
    DB::update('asset_groups', $data, ['id' => $group['id']]);
    audit('asset_group.update', 'asset_group', (int) $group['id'], ['changed' => assets_changed($data, $group)]);
    flash('success', 'Package saved.');
    redirect('assets/groups/' . $group['id']);
}

require __DIR__ . '/_form.php';
