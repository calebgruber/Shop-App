<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

/** Validate the location form. Returns [data, errors]. */
function location_form_data(int $locationId = 0): array
{
    $data = [
        'name'      => str_in('name', 190),
        'parent_id' => id_in('parent_id'),
        'address'   => text_in('address', 2000) ?: null,
        'phone'     => str_in('phone', 50) ?: null,
        'notes'     => text_in('notes') ?: null,
    ];
    $errors = [];
    if ($data['name'] === '') {
        $errors['name'] = 'Please enter a name.';
    }
    $rawParent = $_POST['parent_id'] ?? '';
    if (($locationId && !array_key_exists('parent_id', $_POST)) || ($rawParent !== '' && (!is_string($rawParent) || !ctype_digit($rawParent) || strlen($rawParent) > 10 || (int) $rawParent < 1))) {
        $errors['parent_id'] = 'Please choose a valid parent location.';
    } else {
        $error = projects_location_parent_error($data['parent_id'], $locationId, array_column(DB::all('SELECT id, parent_id FROM locations'), null, 'id'));
        if ($error !== null) {
            $errors['parent_id'] = $error;
        }
    }
    return [$data, $errors];
}
