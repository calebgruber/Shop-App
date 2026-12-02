<?php
defined('APP_ROOT') || exit;
/** @var array $wiki */
$cancel = url(!empty($wiki['id']) ? 'people/wiki/' . $wiki['id'] : 'people/wiki');
?>
<form method="post" class="row row-cards">
    <?= csrf_field() ?>
    <div class="col-lg-9">
        <div class="card">
            <div class="card-body">
                <?= form_input('title', 'Title', $wiki['title'] ?? '', ['required' => true, 'maxlength' => 190, 'placeholder' => 'e.g. Warehouse opening hours']) ?>
                <?= form_textarea('body', 'Content', $wiki['body'] ?? '', ['editor' => true, 'rows' => 20]) ?>
            </div>
        </div>
    </div>
    <div class="col-lg-3">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('settings', 'me-2') ?>Page options</h3></div>
            <div class="card-body">
                <?= form_icon('icon', 'Icon', $wiki['icon'] ?? 'file-text') ?>
                <?= form_switch('is_visible', 'Published', $wiki['is_visible'] ?? 1, ['hint' => 'Unpublished pages are only visible to editors.']) ?>
                <?= form_switch('show_on_dashboard', 'Show on dashboard', $wiki['show_on_dashboard'] ?? 0, ['hint' => 'Pin a link to this page on everyone’s home page.']) ?>
            </div>
            <div class="card-footer d-flex">
                <a href="<?= e($cancel) ?>" class="btn btn-link link-secondary">Cancel</a>
                <button type="submit" class="btn btn-primary ms-auto"><?= icon('device-floppy') ?> Save</button>
            </div>
        </div>
    </div>
</form>
