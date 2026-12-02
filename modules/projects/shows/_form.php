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
                        <div class="col-md-6"><?= form_input('contact_name', ProductionContact::label(), $project['contact_name'] ?? '', ['maxlength' => 190, 'icon' => 'user', 'placeholder' => ProductionContact::label()]) ?></div>
                        <div class="col-md-6">
                            <div class="d-flex gap-2 align-items-start">
                                <div class="flex-fill"><?= form_select('location_id', 'Location', projects_location_options(null, isset($project['location_id']) ? (int) $project['location_id'] : null), $project['location_id'] ?? null, ['empty' => '— No location —']) ?></div>
                                <?php if (can('locations.manage')): ?>
                                    <button type="button" class="btn btn-outline-primary mt-4" data-bs-toggle="modal" data-bs-target="#create-location-modal" aria-label="Create a location" title="Create a location"><?= icon('plus') ?><span class="d-none d-xl-inline">Create</span></button>
                                <?php endif; ?>
                            </div>
                        </div>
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
                    <?php if (values_enabled()): ?><?= form_textarea('invoice_notes', 'Invoice notes', $project['invoice_notes'] ?? '', ['rows' => 2]) ?><?php endif; ?>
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
<?php if (can('locations.manage')): ?>
<div class="modal modal-blur fade" id="create-location-modal" tabindex="-1" aria-labelledby="create-location-title" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="create-location-form" method="post" action="<?= e(url('projects/locations/create')) ?>" data-no-loader>
            <?= csrf_field() ?>
            <div class="modal-header">
                <h3 class="modal-title" id="create-location-title">Create a location</h3>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-danger d-none" id="create-location-error" role="alert" tabindex="-1"></div>
                <div class="mb-3"><label class="form-label required" for="new-location-name">Name</label><input id="new-location-name" name="name" class="form-control" required maxlength="190" autocomplete="off"></div>
                <div class="mb-3"><label class="form-label" for="new-location-parent">Inside location</label>
                    <select class="form-select" id="new-location-parent" name="parent_id">
                        <option value="">— Top level —</option>
                        <?php foreach (projects_location_options(null, null, true) as $id => $option): ?><option value="<?= (int) $id ?>" data-icon="map-pin"><?= e($option['label']) ?></option><?php endforeach; ?>
                    </select>
                    <div class="form-hint">Maximum three levels: location, child, grandchild.</div>
                </div>
                <div class="mb-3"><label class="form-label" for="new-location-address">Address</label><textarea id="new-location-address" name="address" class="form-control" rows="3" maxlength="2000"></textarea></div>
                <div class="mb-3"><label class="form-label" for="new-location-phone">Phone</label><input id="new-location-phone" name="phone" class="form-control" type="tel" maxlength="50"></div>
                <div class="mb-3"><label class="form-label" for="new-location-notes">Notes</label><textarea id="new-location-notes" name="notes" class="form-control" rows="2" maxlength="20000"></textarea></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-link" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><?= icon('plus') ?>Create and select location</button>
            </div>
        </form>
    </div>
</div>
<div id="location-created-status" class="visually-hidden" role="status" aria-live="polite"></div>
<script nonce="<?= e(csp_nonce()) ?>">
(function () {
    var form = document.getElementById('create-location-form');
    var modal = document.getElementById('create-location-modal');
    var error = document.getElementById('create-location-error');
    modal.addEventListener('shown.bs.modal', function () { document.getElementById('new-location-name').focus(); });
    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        var button = form.querySelector('button[type="submit"]');
        if (button.disabled) return;
        button.disabled = true;
        form.setAttribute('aria-busy', 'true');
        error.classList.add('d-none');
        try {
            var response = await fetch(form.action, {method: 'POST', body: new FormData(form), credentials: 'same-origin', headers: {'Accept': 'application/json'}});
            var data = await response.json();
            if (!response.ok || !data.location) throw new Error(data.error || 'Could not create this location. Please try again.');
            var location = data.location;
            [document.getElementById('f_location_id'), document.getElementById('new-location-parent')].forEach(function (select, index) {
                if (index === 1 && !location.can_parent) return;
                if (select.tomselect) {
                    select.tomselect.addOption({value: String(location.id), text: location.label, icon: 'map-pin'});
                    select.tomselect.refreshOptions(false);
                    if (index === 0) select.tomselect.setValue(String(location.id));
                } else {
                    select.add(new Option(location.label, String(location.id)));
                    if (index === 0) {
                        select.value = String(location.id);
                        select.dispatchEvent(new Event('change', {bubbles: true}));
                    }
                }
            });
            window.tabler.Modal.getOrCreateInstance(modal).hide();
            form.reset();
            var parent = document.getElementById('new-location-parent');
            if (parent.tomselect) parent.tomselect.clear(true);
            document.getElementById('location-created-status').textContent = 'Location created and selected: ' + location.label;
        } catch (failure) {
            error.textContent = failure.message || 'Could not create this location. Your show details have not changed.';
            error.classList.remove('d-none');
            error.focus();
        } finally {
            button.disabled = false;
            form.removeAttribute('aria-busy');
        }
    });
})();
</script>
<?php endif; ?>
