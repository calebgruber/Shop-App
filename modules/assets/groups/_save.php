<?php
defined('APP_ROOT') || exit;

/** Validate the asset group form. Returns [data, errors]. */
function asset_group_form_data(?int $id = null): array
{
    $data = [
        'name'        => str_in('name', 120),
        'description' => str_in('description', 255) ?: null,
        'color'       => color_in('color', '#2fb344'),
    ];
    $errors = [];
    if ($data['name'] === '') {
        $errors['name'] = 'Give the package a name.';
    } elseif (DB::value('SELECT 1 FROM asset_groups WHERE name = ? AND id <> ?', [$data['name'], (int) $id])) {
        $errors['name'] = 'A package with this name already exists.';
    }
    return [$data, $errors];
}
