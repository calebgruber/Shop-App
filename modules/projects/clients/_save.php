<?php
defined('APP_ROOT') || exit;

/** Validate the client form. Returns [data, errors]. */
function client_form_data(): array
{
    $data = [
        'name'    => str_in('name', 190),
        'contact' => str_in('contact', 190) ?: null,
        'email'   => email_in('email') ?: null,
        'phone'   => str_in('phone', 50) ?: null,
        'website' => url_in('website') ?: null,
        'address' => text_in('address', 2000) ?: null,
        'notes'   => text_in('notes') ?: null,
    ];
    $errors = [];
    if ($data['name'] === '') {
        $errors['name'] = 'Please enter a name.';
    }
    if (str_in('email', 190) !== '' && !$data['email']) {
        $errors['email'] = 'That email address is not valid.';
    }
    if (str_in('website', 255) !== '' && !$data['website']) {
        $errors['website'] = 'Websites must start with http:// or https://';
    }
    return [$data, $errors];
}
