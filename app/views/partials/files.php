<?php
/** @var string $entityType @var int $entityId */
defined('APP_ROOT') || exit;
$perms = file_entity_permissions()[$entityType] ?? ['admin.access', 'admin.access'];
$canUpload = can($perms[1]);
$list = files_for($entityType, $entityId);
$exts = implode(', ', array_map(fn ($x) => '.' . $x, (array) config('uploads.extensions', [])));
?>
<div class="card">
    <div class="card-header">
        <h3 class="card-title"><?= icon('paperclip', 'me-2') ?>Files <span class="badge bg-primary-lt ms-2"><?= count($list) ?></span></h3>
    </div>
    <?php if ($canUpload): ?>
        <div class="card-body border-bottom">
            <form method="post" action="<?= e(url('files')) ?>" enctype="multipart/form-data" class="row g-2 align-items-center">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="upload">
                <input type="hidden" name="entity_type" value="<?= e($entityType) ?>">
                <input type="hidden" name="entity_id" value="<?= (int) $entityId ?>">
                <input type="hidden" name="return" value="<?= e(current_route()) ?>">
                <input type="hidden" name="return_tab" value="<?= e(str_in('tab', 40, 'get')) ?>">
                <div class="col">
                    <input type="file" name="files[]" class="form-control" multiple required accept="<?= e($exts) ?>">
                    <small class="form-hint">Max <?= e(human_bytes((int) config('uploads.max_bytes', 10485760))) ?> each.</small>
                </div>
                <div class="col-auto"><button class="btn btn-primary" type="submit"><?= icon('upload') ?> Upload</button></div>
            </form>
        </div>
    <?php endif; ?>
    <?php if (!$list): ?>
        <div class="card-body"><?= empty_state('No files yet', 'Upload documents, photos and paperwork here.', 'files') ?></div>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($list as $f): ?>
                <div class="list-group-item">
                    <div class="row align-items-center">
                        <div class="col-auto"><span class="avatar bg-primary-lt"><?= icon(file_icon($f['mime'])) ?></span></div>
                        <div class="col text-truncate">
                            <a href="<?= e(url('files/' . (int) $f['id'])) ?>" class="text-reset d-block text-truncate" data-no-loader><?= e($f['original_name']) ?></a>
                            <div class="text-secondary small"><?= e(human_bytes((int) $f['size'])) ?> · <?= e(full_name($f)) ?> · <?= e(time_ago($f['created_at'])) ?></div>
                        </div>
                        <?php if ($canUpload): ?>
                            <div class="col-auto">
                                <?= post_button(url('files'), '', 'trash', 'btn-ghost-danger btn-icon btn-sm', ['action' => 'delete', 'id' => (int) $f['id'], 'return' => current_route(), 'return_tab' => str_in('tab', 40, 'get')], 'Delete this file?') ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
