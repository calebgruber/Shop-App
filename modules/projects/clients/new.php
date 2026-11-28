<?php
defined('APP_ROOT') || exit;
require_perm('clients.manage');
require __DIR__ . '/_save.php';

page(['title' => 'New client', 'back' => url('projects/clients'), 'menu' => 'clients']);

if (is_post()) {
    [$data, $errors] = client_form_data();
    if ($errors) {
        fail_back($errors);
    }
    $id = DB::insert('clients', $data);
    audit('client.create', 'client', $id, ['name' => $data['name']]);
    flash('success', 'Client created.');
    redirect('projects/clients/' . $id);
}

$client = [];
require __DIR__ . '/_form.php';
