<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';
/** @var array $project */
$pid = (int) ($project['id'] ?? 0);
?>
<form method="post">
    <?= csrf_field() ?>
    <div class="row row-cards">
        <div class="col-lg-8">
            <div class="card">
                <div class="card-header"><h3 class="card-title"><?= icon('confetti', 'me-2') ?>Project details</h3></div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-8"><?= form_input('name', 'Project name', $project['name'] ?? '', ['required' => true, 'icon' => 'confetti', 'maxlength' => 190, 'placeholder' => 'e.g. Summer Gala 2026']) ?></div>
                        <div class="col-md-4"><?= form_select('type_id', 'Type', options_lookup('project_types'), $project['type_id'] ?? null, ['empty' => '— None —']) ?></div>
                        <div class="col-md-6"><?= form_select('client_id', 'Client', projects_client_options(false, isset($project['client_id']) ? (int) $project['client_id'] : null), $project['client_id'] ?? null, ['empty' => '— No client —', 'hint' => can('clients.manage') ? 'Missing? Add it under Clients first.' : '']) ?></div>
                        <div class="col-md-6"><?= form_select('location_id', 'Location', projects_location_options(null, isset($project['location_id']) ? (int) $project['location_id'] : null), $project['location_id'] ?? null, ['empty' => '— No location —']) ?></div>
                        <div class="col-md-6"><?= form_select('manager_id', 'Project manager', options_users(), $project['manager_id'] ?? auth_id(), ['empty' => '— Unassigned —']) ?></div>
                        <div class="col-md-6"><?= form_select('parent_id', 'Parent project', projects_parent_options($pid), $project['parent_id'] ?? null, ['empty' => '— None —', 'hint' => 'Group sub-projects (e.g. multi-venue tours) under a parent.']) ?></div>
                    </div>
                    <?= form_selectgroup('status_id', 'Status', projects_status_options(), $project['status_id'] ?? null) ?>
                    <?= form_textarea('description', 'Description', $project['description'] ?? '', ['rows' => 4, 'placeholder' => 'Brief, schedule, special requirements…']) ?>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card mb-3">
                <div class="card-header"><h3 class="card-title"><?= icon('calendar', 'me-2') ?>Dates</h3></div>
                <div class="card-body">
                    <?= form_datetime('start_at', 'Starts', $project['start_at'] ?? '', ['default_time' => '09:00']) ?>
                    <?= form_datetime('end_at', 'Ends', $project['end_at'] ?? '', ['default_time' => '23:00', 'hint' => 'Must be on or after the start.']) ?>
                    <hr class="my-3">
                    <?= form_datetime('deliver_at', 'Deliver / collect kit', $project['deliver_at'] ?? '', ['default_time' => '08:00']) ?>
                    <?= form_datetime('return_at', 'Kit returned', $project['return_at'] ?? '', ['default_time' => '12:00']) ?>
                </div>
            </div>
            <div class="card">
                <div class="card-header"><h3 class="card-title"><?= icon('notes', 'me-2') ?>Paperwork notes</h3></div>
                <div class="card-body">
                    <?= form_textarea('invoice_notes', 'Invoice notes', $project['invoice_notes'] ?? '', ['rows' => 2]) ?>
                    <?= form_textarea('delivery_notes', 'Delivery notes', $project['delivery_notes'] ?? '', ['rows' => 2]) ?>
                </div>
            </div>
        </div>
        <div class="col-12">
            <div class="card">
                <div class="card-footer text-end">
                    <a href="<?= e(url($pid ? 'projects/shows/' . $pid : 'projects/shows')) ?>" class="btn btn-link">Cancel</a>
                    <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save project</button>
                </div>
            </div>
        </div>
    </div>
</form>
