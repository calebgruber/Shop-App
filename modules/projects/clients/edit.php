<?php
defined('APP_ROOT') || exit;
require_perm('clients.manage');
require __DIR__ . '/_save.php';

$client = DB::one('SELECT * FROM clients WHERE id = ?', [route_id()]) ?? abort(404);
page(['title' => 'Edit ' . $client['name'], 'back' => url('projects/clients/' . $client['id'])]);

if (is_post()) {
    [$data, $errors] = client_form_data();
    if ($errors) {
        fail_back($errors);
    }
    $data['archived'] = bool_in('archived');
    DB::update('clients', $data, ['id' => $client['id']]);
    audit('client.update', 'client', $client['id']);
    flash('success', 'Client saved.');
    redirect('projects/clients/' . $client['id']);
}

require __DIR__ . '/_form.php';
