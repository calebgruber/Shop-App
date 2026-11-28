<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

/** Validate the location form. Returns [data, errors]. */
function location_form_data(int $locationId = 0): array
{
    $data = [
        'name'      => str_in('name', 190),
        'parent_id' => id_in('parent_id'),
        'client_id' => id_in('client_id'),
        'address'   => text_in('address', 2000) ?: null,
        'phone'     => str_in('phone', 50) ?: null,
        'notes'     => text_in('notes') ?: null,
    ];
    $errors = [];
    if ($data['name'] === '') {
        $errors['name'] = 'Please enter a name.';
    }
    if ($data['parent_id']) {
        $byId = array_column(DB::all('SELECT id, parent_id FROM locations'), null, 'id');
        if (!isset($byId[$data['parent_id']])) {
            $errors['parent_id'] = 'That parent location no longer exists.';
        } elseif ($locationId && projects_location_is_within($data['parent_id'], $locationId, $byId)) {
            $errors['parent_id'] = 'A location cannot sit inside itself or one of its children.';
        }
    }
    if ($data['client_id'] && !DB::value('SELECT 1 FROM clients WHERE id = ?', [$data['client_id']])) {
        $errors['client_id'] = 'That client no longer exists.';
    }
    return [$data, $errors];
}
