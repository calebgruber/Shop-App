<?php
defined('APP_ROOT') || exit;
/** @var array $client */
?>
<form method="post" class="card">
    <?= csrf_field() ?>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6"><?= form_input('name', 'Name', $client['name'] ?? '', ['required' => true, 'icon' => 'building-store', 'maxlength' => 190]) ?></div>
            <div class="col-md-6"><?= form_input('contact', 'Contact person', $client['contact'] ?? '', ['icon' => 'user', 'maxlength' => 190]) ?></div>
            <div class="col-md-4"><?= form_input('email', 'Email', $client['email'] ?? '', ['type' => 'email', 'icon' => 'mail', 'maxlength' => 190]) ?></div>
            <div class="col-md-4"><?= form_input('phone', 'Phone', $client['phone'] ?? '', ['type' => 'tel', 'icon' => 'phone', 'maxlength' => 50]) ?></div>
            <div class="col-md-4"><?= form_input('website', 'Website', $client['website'] ?? '', ['type' => 'url', 'icon' => 'world', 'placeholder' => 'https://']) ?></div>
            <div class="col-md-6"><?= form_textarea('address', 'Address', $client['address'] ?? '') ?></div>
            <div class="col-md-6"><?= form_textarea('notes', 'Notes', $client['notes'] ?? '') ?></div>
        </div>
        <?php if (!empty($client['id'])): ?>
            <?= form_switch('archived', 'Archived', $client['archived'] ?? 0, ['hint' => 'Archived clients are hidden from pickers.']) ?>
        <?php endif; ?>
    </div>
    <div class="card-footer text-end">
        <a href="<?= e(url(!empty($client['id']) ? 'projects/clients/' . $client['id'] : 'projects/clients')) ?>" class="btn btn-link">Cancel</a>
        <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save</button>
    </div>
</form>
