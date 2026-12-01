<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';
/** @var array $location */
$lid = (int) ($location['id'] ?? 0);
?>
<form method="post" class="card">
    <?= csrf_field() ?>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6"><?= form_input('name', 'Name', $location['name'] ?? '', ['required' => true, 'icon' => 'map-pin', 'maxlength' => 190, 'placeholder' => 'e.g. Royal Albert Hall']) ?></div>
            <div class="col-md-6"><?= form_input('phone', 'Phone', $location['phone'] ?? '', ['type' => 'tel', 'icon' => 'phone', 'maxlength' => 50]) ?></div>
            <div class="col-md-6"><?= form_select('parent_id', 'Inside location', projects_location_options($lid ?: null, isset($location['parent_id']) ? (int) $location['parent_id'] : null, true), $location['parent_id'] ?? null, ['empty' => '— Top level —', 'hint' => 'Maximum three levels: location, child, grandchild. Moving a location also moves its children.']) ?></div>
            <div class="col-md-6"><?= form_textarea('address', 'Address', $location['address'] ?? '', ['rows' => 4]) ?></div>
            <div class="col-md-6"><?= form_textarea('notes', 'Notes', $location['notes'] ?? '', ['rows' => 4, 'placeholder' => 'Access, parking, load-in, power…']) ?></div>
        </div>
        <?php if ($lid): ?>
            <?= form_switch('archived', 'Archived', $location['archived'] ?? 0, ['hint' => 'Archived locations are hidden from pickers.']) ?>
        <?php endif; ?>
    </div>
    <div class="card-footer text-end">
        <a href="<?= e(url($lid ? 'projects/locations/' . $lid : 'projects/locations')) ?>" class="btn btn-link">Cancel</a>
        <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save</button>
    </div>
</form>
