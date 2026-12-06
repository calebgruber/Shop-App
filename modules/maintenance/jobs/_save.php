<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

/** Validate the job form. Returns [data, assetIds, errors]. */
function maint_job_form_data(): array
{
    $statuses = maint_statuses();
    $data = [
        'title'        => str_in('title', 190),
        'description'  => text_in('description', 20000) ?: null,
        'status_id'    => id_in('status_id'),
        'priority'     => int_in('priority', 5),
        'assigned_to'  => id_in('assigned_to'),
        'due_at'       => datetime_in('due_at'),
        'block_assets' => bool_in('block_assets'),
        'flag_assets'  => bool_in('flag_assets'),
    ];
    $errors = [];
    if ($data['title'] === '') {
        $errors['title'] = 'Please describe the job.';
    }
    if ($data['status_id'] !== null && !isset($statuses[$data['status_id']])) {
        $errors['status_id'] = 'Pick a valid status.';
    }
    if ($data['status_id'] === null && $statuses) {
        $errors['status_id'] = 'Pick a status.';
    }
    if ($data['priority'] < 1 || $data['priority'] > 10) {
        $errors['priority'] = 'Priority must be between 1 and 10.';
    }
    if ($data['assigned_to'] !== null && !DB::value('SELECT 1 FROM users WHERE id = ? AND deleted_at IS NULL', [$data['assigned_to']])) {
        $errors['assigned_to'] = 'Pick a valid user.';
    }
    $rawDue = $_POST['due_at']['date'] ?? '';
    if (is_string($rawDue) && $rawDue !== '' && $data['due_at'] === null) {
        $errors['due_at'] = 'Enter the date as YYYY-MM-DD.';
    }
    return [$data, ids_in('assets'), $errors];
}
