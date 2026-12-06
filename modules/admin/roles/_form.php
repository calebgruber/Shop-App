<?php
defined('APP_ROOT') || exit;
/** @var array $role */
$current = admin_role_perms($role);
$oldPerms = old('perms');
$checked = is_array($oldPerms) ? $oldPerms : $current;
$isFull = old('full') !== null ? old('full') === '1' : in_array('*', $current, true);
$groupMeta = [];
foreach (modules() as $key => $m) {
    $groupMeta[$key] = $m;
}
?>
<form method="post" class="row row-cards">
    <?= csrf_field() ?>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('shield-lock', 'me-2') ?>Role</h3></div>
            <div class="card-body">
                <?= form_input('name', 'Name', $role['name'] ?? '', ['required' => true, 'maxlength' => 100]) ?>
                <?= form_textarea('description', 'Description', $role['description'] ?? '', ['rows' => 3, 'maxlength' => 255]) ?>
                <?= form_color('color', 'Colour', $role['color'] ?? '#066fd1') ?>
                <?= form_switch('full', 'Full access (*)', $isFull, ['large' => true, 'hint' => 'Grants every permission, including ones added in future. Ticked permissions below are ignored.']) ?>
                <?php if ($e = error_for('full')): ?><div class="alert alert-danger mb-0"><?= e($e) ?></div><?php endif; ?>
            </div>
            <div class="card-footer d-flex">
                <a href="<?= e(url('admin/roles')) ?>" class="btn btn-link">Cancel</a>
                <button type="submit" class="btn btn-primary ms-auto"><?= icon('device-floppy') ?> Save role</button>
            </div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="row row-cards">
            <?php foreach (admin_permission_groups() as $group => $items):
                $m = $groupMeta[$group] ?? ['label' => ucfirst($group), 'icon' => 'lock', 'color' => '#066fd1'];
                $all = !array_diff(array_keys($items), $checked);
            ?>
                <div class="col-md-6">
                    <div class="card h-100">
                        <div class="card-status-start" style="background:<?= e($m['color']) ?>"></div>
                        <div class="card-header">
                            <h3 class="card-title"><span class="me-2" style="color:<?= e($m['color']) ?>"><?= icon($m['icon']) ?></span><?= e($m['label']) ?></h3>
                            <div class="card-actions">
                                <label class="form-check form-check-inline m-0" title="Grants every permission in this group">
                                    <input class="form-check-input" type="checkbox" name="groups[]" value="<?= e($group) ?>">
                                    <span class="form-check-label small text-secondary">Grant all</span>
                                </label>
                            </div>
                        </div>
                        <div class="card-body">
                            <?php foreach ($items as $key => $desc): ?>
                                <label class="form-check">
                                    <input class="form-check-input" type="checkbox" name="perms[]" value="<?= e($key) ?>" <?= in_array($key, $checked, true) ? 'checked' : '' ?>>
                                    <span class="form-check-label"><?= e($desc) ?></span>
                                    <span class="form-check-description font-monospace"><?= e($key) ?></span>
                                </label>
                            <?php endforeach; ?>
                            <?php if ($all): ?><div class="small text-success"><?= icon('circle-check') ?> All permissions granted</div><?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</form>
