<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';
require_perm('locations.manage');
require __DIR__ . '/_save.php';

$location = DB::one('SELECT * FROM locations WHERE id = ?', [route_id()]) ?? abort(404);
page(['title' => 'Edit ' . $location['name'], 'back' => url('projects/locations/' . $location['id']), 'menu' => 'locations']);

if (is_post()) {
    [$data, $errors] = location_form_data((int) $location['id']);
    if ($errors) {
        fail_back($errors);
    }
    $data['archived'] = bool_in('archived');
    $changed = array_keys(array_filter($data, fn ($v, $k) => (string) $v !== (string) ($location[$k] ?? ''), ARRAY_FILTER_USE_BOTH));
    DB::update('locations', $data, ['id' => $location['id']]);
    audit('location.update', 'location', $location['id'], ['fields' => $changed]);
    flash('success', 'Location saved.');
    redirect('projects/locations/' . $location['id']);
}

require __DIR__ . '/_form.php';
