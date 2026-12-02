<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';
require_perm('locations.manage');
page(['layout' => false]);

if (!is_post()) {
    header('Allow: POST');
    json_response(['error' => 'Use POST to create a location.'], 405);
}
if (!csrf_valid()) {
    json_response(['error' => 'Your form expired. Refresh the page before trying again.'], 419);
}
[$data, $errors] = projects_location_creation_data();
if ($errors) {
    json_response(['error' => implode(' ', $errors), 'errors' => $errors], 422);
}
$id = DB::insert('locations', $data);
audit('location.create', 'location', $id, ['name' => $data['name']]);
$options = projects_location_options(null, $id);
$parentOptions = projects_location_options(null, null, true);
json_response(['location' => ['id' => $id, 'name' => $data['name'], 'label' => $options[$id]['label'], 'can_parent' => isset($parentOptions[$id])]], 201);
