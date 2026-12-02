<?php
defined('APP_ROOT') || exit;
/** @var array $job @var array $assetIds */
$statusOptions = maint_status_options();
$selectedAssets = old('assets') !== null ? array_map('intval', (array) old('assets')) : $assetIds;
$cancel = url(!empty($job['id']) ? 'maintenance/jobs/' . $job['id'] : 'maintenance/jobs');
?>
<form method="post" class="row row-cards">
    <?= csrf_field() ?>
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('clipboard-text', 'me-2') ?>Job details</h3></div>
            <div class="card-body">
                <?= form_input('title', 'Title', $job['title'] ?? '', ['required' => true, 'icon' => 'tool', 'maxlength' => 190, 'placeholder' => 'e.g. Moving head fan noisy']) ?>
                <?= form_textarea('description', 'Description', $job['description'] ?? '', ['rows' => 5, 'placeholder' => 'What is wrong? What has been tried?']) ?>
                <?php if ($statusOptions): ?>
                    <?= form_selectgroup('status_id', 'Status', $statusOptions, $job['status_id'] ?? maint_default_status_id(), ['required' => true]) ?>
                <?php endif; ?>
                <?= form_select('assets', 'Assets', maint_asset_options($selectedAssets), $selectedAssets, [
                    'multiple'    => true,
                    'remote'      => url('search', ['format' => 'json', 'type' => 'assets']),
                    'placeholder' => 'Search by tag, serial or type…',
                    'hint'        => 'The assets affected by this job.',
                ]) ?>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('adjustments', 'me-2') ?>Planning</h3></div>
            <div class="card-body">
                <?= form_range('priority', 'Priority (1 = highest)', (int) ($job['priority'] ?? 5), 1, 10, ['hint' => '1–2 critical · 3–4 high · 5–6 normal · 7–8 low · 9–10 minimal']) ?>
                <?= form_select('assigned_to', 'Assigned to', options_users(), $job['assigned_to'] ?? null, ['empty' => '— Unassigned —']) ?>
                <?= form_datetime('due_at', 'Due', $job['due_at'] ?? '', ['default_time' => '17:00']) ?>
                <?= form_switch('flag_assets', 'Flag assets', $job['flag_assets'] ?? 1, ['hint' => 'Show a warning on the linked assets.']) ?>
                <?= form_switch('block_assets', 'Block assets', $job['block_assets'] ?? 0, ['hint' => 'Prevent the linked assets being added to projects while the job is open.']) ?>
            </div>
            <div class="card-footer text-end">
                <a href="<?= e($cancel) ?>" class="btn btn-link">Cancel</a>
                <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save</button>
            </div>
        </div>
    </div>
</form>
