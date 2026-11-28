<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';
require_perm('locations.manage');
require __DIR__ . '/_save.php';

page(['title' => 'New location', 'back' => url('projects/locations'), 'menu' => 'locations']);

if (is_post()) {
    [$data, $errors] = location_form_data();
    if ($errors) {
        fail_back($errors);
    }
    $id = DB::insert('locations', $data);
    audit('location.create', 'location', $id, ['name' => $data['name']]);
    flash('success', 'Location created.');
    redirect('projects/locations/' . $id);
}

$location = ['parent_id' => int_in('parent', null, 'get'), 'client_id' => int_in('client', null, 'get')];
require __DIR__ . '/_form.php';
