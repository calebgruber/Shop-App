<?php
defined('APP_ROOT') || exit;
/** @var array $module @var array $step */
$moduleUrl = 'people/training/' . (int) $module['id'];
?>
<form method="post">
    <?= csrf_field() ?>
    <div class="card">
        <div class="card-header"><h3 class="card-title"><?= icon('list-numbers', 'me-2') ?><?= !empty($step['id']) ? 'Edit step' : 'New step' ?></h3></div>
        <div class="card-body">
            <?= form_input('title', 'Title', $step['title'] ?? '', ['required' => true, 'maxlength' => 190, 'placeholder' => 'e.g. Inspecting a harness']) ?>
            <?= form_textarea('body', 'Content', $step['body'] ?? '', ['editor' => true, 'rows' => 16]) ?>
        </div>
        <div class="card-footer d-flex">
            <a href="<?= e(url($moduleUrl, ['tab' => 'steps'])) ?>" class="btn btn-link link-secondary">Cancel</a>
            <?php if (empty($step['id'])): ?>
                <button type="submit" name="then" value="new" class="btn btn-outline-primary ms-auto me-2"><?= icon('plus') ?> Save &amp; add another</button>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary<?= empty($step['id']) ? '' : ' ms-auto' ?>"><?= icon('device-floppy') ?> Save step</button>
        </div>
    </div>
</form>
