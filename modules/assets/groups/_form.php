<?php
defined('APP_ROOT') || exit;
/** @var array $group */
?>
<div class="row justify-content-center">
    <div class="col-lg-7">
        <form method="post" class="card">
            <?= csrf_field() ?>
            <div class="card-header"><h3 class="card-title"><?= icon('stack-2', 'me-2') ?>Package details</h3></div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-8"><?= form_input('name', 'Name', $group['name'] ?? '', ['required' => true, 'maxlength' => 120, 'placeholder' => 'e.g. Rig A, Touring kit, Loaned out']) ?></div>
                    <div class="col-md-4"><?= form_color('color', 'Colour', $group['color'] ?? '#2fb344') ?></div>
                </div>
                <?= form_input('description', 'Description', $group['description'] ?? '', ['maxlength' => 255]) ?>
            </div>
            <div class="card-footer text-end">
                <a href="<?= e(url(!empty($group['id']) ? 'assets/groups/' . $group['id'] : 'assets/groups')) ?>" class="btn btn-link">Cancel</a>
                <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save</button>
            </div>
        </form>
    </div>
</div>
