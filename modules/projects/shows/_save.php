<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

/** Validate the project form. Returns [data, errors]. */
function projects_form_data(int $projectId = 0): array
{
    $data = [
        'name'           => str_in('name', 190),
        'contact_name'   => str_in('contact_name', 190),
        'location_id'    => id_in('location_id'),
        'manager_id'     => id_in('manager_id'),
        'type_id'        => id_in('type_id'),
        'status_id'      => id_in('status_id'),
        'parent_id'      => id_in('parent_id'),
        'start_at'       => datetime_in('start_at'),
        'end_at'         => datetime_in('end_at'),
        'deliver_at'     => datetime_in('deliver_at'),
        'return_at'      => datetime_in('return_at'),
        'description'    => text_in('description', 20000) ?: null,
        'invoice_notes'  => text_in('invoice_notes', 5000) ?: null,
        'delivery_notes' => text_in('delivery_notes', 5000) ?: null,
    ];
    if (!values_enabled()) {
        unset($data['invoice_notes']);
    }
    $errors = [];
    $contact = $_POST['contact_name'] ?? '';
    if (!is_string($contact) || !mb_check_encoding($contact, 'UTF-8') || mb_strlen($contact) > 190) {
        $errors['contact_name'] = 'Please enter a contact name of up to 190 characters.';
    }
    if ($data['name'] === '') {
        $errors['name'] = 'Please enter a project name.';
    }
    $lookups = [
        'location_id' => 'locations',
        'manager_id'  => 'users',
        'type_id'     => 'project_types',
        'status_id'   => 'project_statuses',
        'parent_id'   => 'projects',
    ];
    foreach ($lookups as $field => $table) {
        if ($data[$field] !== null && !DB::value('SELECT 1 FROM `' . $table . '` WHERE id = ?', [$data[$field]])) {
            $errors[$field] = 'Please choose a valid option.';
        }
    }
    if ($projectId && $data['parent_id'] === $projectId) {
        $errors['parent_id'] = 'A project cannot be its own parent.';
    }
    foreach (['start_at', 'end_at', 'deliver_at', 'return_at'] as $f) {
        $raw = $_POST[$f] ?? null;
        if (is_array($raw) && is_string($raw['date'] ?? null) && $raw['date'] !== '' && $data[$f] === null) {
            $errors[$f] = 'Please enter a valid date (YYYY-MM-DD).';
        }
    }
    if ($data['start_at'] && !$data['end_at']) {
        $data['end_at'] = substr($data['start_at'], 0, 10) . ' 23:59:00';
    }
    if ($data['end_at'] && !$data['start_at']) {
        $errors['start_at'] = 'Please enter a start date as well.';
    }
    if ($data['start_at'] && $data['end_at'] && $data['end_at'] < $data['start_at']) {
        $errors['end_at'] = 'The end must be on or after the start.';
    }
    if ($data['deliver_at'] && $data['return_at'] && $data['return_at'] < $data['deliver_at']) {
        $errors['return_at'] = 'Return must be on or after delivery.';
    }
    return [$data, $errors];
}
