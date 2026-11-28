<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

/** Validate the training module form: [data, errors]. */
function people_module_form_data(): array
{
    $data = [
        'name'        => str_in('name', 190),
        'description' => text_in('description', 5000) ?: null,
        'color'       => color_in('color', '#d6336c'),
        'icon'        => icon_in('icon', 'school'),
        'is_visible'  => bool_in('is_visible'),
    ];
    $errors = [];
    if ($data['name'] === '') {
        $errors['name'] = 'Please enter a name.';
    }
    return [$data, $errors];
}
