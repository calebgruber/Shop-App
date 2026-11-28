<?php
defined('APP_ROOT') || exit;
/** @var array $module */
$cancel = url(!empty($module['id']) ? 'people/training/' . $module['id'] : 'people/training');
?>
<form method="post" class="row row-cards">
    <?= csrf_field() ?>
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('school', 'me-2') ?>Module</h3></div>
            <div class="card-body">
                <?= form_input('name', 'Name', $module['name'] ?? '', ['required' => true, 'maxlength' => 190, 'placeholder' => 'e.g. Working at height']) ?>
                <?= form_textarea('description', 'Description', $module['description'] ?? '', ['rows' => 4, 'placeholder' => 'What will people learn?']) ?>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('palette', 'me-2') ?>Appearance</h3></div>
            <div class="card-body">
                <?= form_color('color', 'Colour', $module['color'] ?? '#d6336c') ?>
                <?= form_icon('icon', 'Icon', $module['icon'] ?? 'school') ?>
                <?= form_switch('is_visible', 'Visible to everyone', $module['is_visible'] ?? 1, ['hint' => 'Hidden modules are only shown to training managers.']) ?>
            </div>
            <div class="card-footer d-flex">
                <a href="<?= e($cancel) ?>" class="btn btn-link link-secondary">Cancel</a>
                <button type="submit" class="btn btn-primary ms-auto"><?= icon('device-floppy') ?> Save</button>
            </div>
        </div>
    </div>
</form>
