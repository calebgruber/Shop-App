<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';
require_perm('projects.settings');
require_once APP_ROOT . '/modules/projects/shows/_operation_sessions.php';

$tab = enum_in('tab', ['statuses', 'types', 'operations'], 'statuses', 'get');

if (is_post() && input('action') === 'operation_status_save') {
    if (!csrf_valid()) {
        abort(419);
    }
    try {
        DB::transaction(function () {
            $statuses = DB::all('SELECT id,name,is_cancelled FROM project_statuses FOR UPDATE');
            $rules = projects_operation_status_validate_rules(input('rules'), $statuses);
            DB::run('DELETE FROM project_operation_status_rules');
            $names = array_column($statuses, 'name', 'id');
            $logged = [];
            foreach ($rules as $operation => $triggers) {
                foreach ($triggers as $trigger => $statusId) {
                    DB::insert('project_operation_status_rules', ['operation' => $operation, 'trigger_event' => $trigger, 'status_id' => $statusId]);
                    $logged[$operation . '.' . $trigger] = $names[$statusId];
                }
            }
            audit('project_settings.operation_status', 'project_settings', null, $logged);
        });
        flash('success', 'Operation status rules saved.');
    } catch (InvalidArgumentException $e) {
        flash('danger', $e->getMessage());
    }
    redirect('projects/settings', ['tab' => 'operations']);
}

if (is_post()) {
    $action = enum_in('action', ['status_save', 'status_delete', 'type_save', 'type_delete']) ?? abort(400);
    $isStatus = str_starts_with($action, 'status_');
    $table = $isStatus ? 'project_statuses' : 'project_types';
    $entity = $isStatus ? 'project_status' : 'project_type';
    $fk = $isStatus ? 'status_id' : 'type_id';
    $id = id_in('id');
    $row = $id ? (DB::one("SELECT * FROM $table WHERE id = ?", [$id]) ?? abort(404)) : null;
    $backTab = $isStatus ? 'statuses' : 'types';

    if (str_ends_with($action, '_delete')) {
        $row ?? abort(404);
        $used = (int) DB::value("SELECT COUNT(*) FROM projects WHERE $fk = ?", [$row['id']]);
        if ($used > 0) {
            flash('danger', '“' . $row['name'] . '” is used by ' . $used . ' project(s) and cannot be deleted.');
            redirect('projects/settings', ['tab' => $backTab]);
        }
        if ($isStatus && (int) DB::value('SELECT COUNT(*) FROM project_statuses') <= 1) {
            flash('danger', 'You need at least one project status.');
            redirect('projects/settings', ['tab' => $backTab]);
        }
        DB::delete($table, ['id' => $row['id']]);
        audit($entity . '.delete', $entity, (int) $row['id'], ['name' => $row['name']]);
        flash('success', '“' . $row['name'] . '” deleted.');
        redirect('projects/settings', ['tab' => $backTab]);
    }

    $data = ['name' => str_in('name', 120), 'color' => color_in('color')];
    if ($isStatus) {
        $data += [
            'description'     => str_in('description', 255) ?: null,
            'assets_released' => bool_in('assets_released'),
            'is_cancelled'    => bool_in('is_cancelled'),
        ];
    } else {
        foreach (['uses_assets', 'uses_finance', 'uses_files'] as $k) {
            if ($k === 'uses_finance' && !values_enabled()) {
                continue;
            }
            $data[$k] = bool_in($k);
        }
    }
    if ($data['name'] === '') {
        fail_back(['name' => 'Please enter a name.']);
    }
    if (DB::value("SELECT 1 FROM $table WHERE name = ? AND id <> ?", [$data['name'], $row['id'] ?? 0])) {
        fail_back(['name' => 'That name is already in use.']);
    }
    if ($row) {
        DB::update($table, $data, ['id' => $row['id']]);
        if ($isStatus && $data['is_cancelled']) {
            // Operations must never move a show into a cancelled status.
            DB::delete('project_operation_status_rules', ['status_id' => $row['id']]);
        }
        audit($entity . '.update', $entity, (int) $row['id'], $data);
        flash('success', '“' . $data['name'] . '” saved.');
    } else {
        $data['sort_order'] = (int) DB::value("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM $table");
        $newId = DB::insert($table, $data);
        audit($entity . '.create', $entity, $newId, $data);
        flash('success', '“' . $data['name'] . '” added.');
    }
    redirect('projects/settings', ['tab' => $backTab]);
}

$statuses = DB::all('SELECT s.*, (SELECT COUNT(*) FROM projects p WHERE p.status_id = s.id) AS used FROM project_statuses s ORDER BY s.sort_order, s.name');
$types = DB::all('SELECT t.*, (SELECT COUNT(*) FROM projects p WHERE p.type_id = t.id) AS used FROM project_types t ORDER BY t.sort_order, t.name');

$isStatusTab = $tab === 'statuses';
$isOperationsTab = $tab === 'operations';
$operationRules = $isOperationsTab ? projects_operation_status_rules() : [];
$modal = $isStatusTab ? '#statusModal' : '#typeModal';
$blank = $isStatusTab
    ? ['id' => '', 'name' => '', 'color' => '#066fd1', 'description' => '', 'assets_released' => 0, 'is_cancelled' => 0]
    : ['id' => '', 'name' => '', 'color' => '#066fd1', 'uses_assets' => 1, 'uses_finance' => 1, 'uses_files' => 1];
if (!values_enabled()) {
    unset($blank['uses_finance']);
}

page([
    'title'    => 'Project settings',
    'subtitle' => 'Statuses, types and operation status rules used by projects',
    'actions'  => $isOperationsTab ? '' : '<button type="button" class="btn btn-primary" ' . projects_fill_attrs($modal, $blank, $isStatusTab ? 'New status' : 'New type') . '>'
        . icon('plus') . ' ' . ($isStatusTab ? 'New status' : 'New type') . '</button>',
]);
$sortAttrs = fn (string $t) => 'data-sortable data-sort-url="' . e(url('sort')) . '" data-sort-table="' . $t . '"';
$flag = fn ($on, string $label, string $ic) => $on
    ? '<span class="badge bg-green-lt me-1">' . icon($ic) . ' ' . e($label) . '</span>'
    : '<span class="badge bg-secondary-lt text-decoration-line-through me-1">' . e($label) . '</span>';
?>
<div class="card">
    <div class="card-header">
        <?= tabs([
            'statuses' => ['label' => 'Statuses', 'url' => url('projects/settings'), 'icon' => 'flag', 'badge' => count($statuses)],
            'types'    => ['label' => 'Types', 'url' => url('projects/settings', ['tab' => 'types']), 'icon' => 'category', 'badge' => count($types)],
            'operations' => ['label' => 'Operation status', 'url' => url('projects/settings', ['tab' => 'operations']), 'icon' => 'barcode'],
        ], $tab) ?>
    </div>
    <?php if ($isOperationsTab):
        $choosable = array_values(array_filter($statuses, fn ($s) => !$s['is_cancelled']));
    ?>
        <div class="card-body border-bottom text-secondary small"><?= icon('info-circle') ?> Optionally change a show’s status automatically as operations run.
            <strong>When started</strong> applies on the first scan of that operation; <strong>When finished / complete</strong> applies once every product has completed the step
            (checked on each scan and when an operator finishes a session). Leave a rule on <em>No change</em> to keep the status as it is.
            Automatic changes only move a show forward in the status order from the Statuses tab, never touch a cancelled show, never choose a cancelled status,
            and never release stock that is still out. Each change is recorded in the show’s log.</div>
        <form method="post" action="<?= e(url('projects/settings', ['tab' => 'operations'])) ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="operation_status_save">
            <div class="table-responsive">
                <table class="table table-vcenter card-table">
                    <caption class="visually-hidden">Automatic show status per operation</caption>
                    <thead><tr><th scope="col">Operation</th><?php foreach (projects_operation_status_triggers() as $label): ?><th scope="col"><?= e($label) ?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                    <?php foreach (projects_operation_labels() as $operation => $operationLabel): ?>
                        <tr>
                            <th scope="row"><?= e($operationLabel) ?></th>
                            <?php foreach (projects_operation_status_triggers() as $trigger => $triggerLabel): $selected = $operationRules[$operation][$trigger] ?? 0; ?>
                                <td><label class="visually-hidden" for="rule-<?= e($operation . '-' . $trigger) ?>"><?= e($operationLabel . ': ' . $triggerLabel) ?></label>
                                    <select class="form-select" id="rule-<?= e($operation . '-' . $trigger) ?>" name="rules[<?= e($operation) ?>][<?= e($trigger) ?>]">
                                        <option value="">No change</option>
                                        <?php foreach ($choosable as $s): ?><option value="<?= (int) $s['id'] ?>"<?= (int) $s['id'] === $selected ? ' selected' : '' ?>><?= e($s['name']) ?></option><?php endforeach; ?>
                                    </select></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="card-footer text-end"><button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save rules</button></div>
        </form>
    <?php elseif ($isStatusTab): ?>
        <div class="card-body border-bottom text-secondary small"><?= icon('info-circle') ?> Drag rows to set the order statuses appear in pickers. <strong>Assets released</strong> means kit on projects in that status is free for other bookings; <strong>cancelled</strong> statuses are excluded from totals and the overview.</div>
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead><tr><th class="w-1"></th><th>Status</th><th>Description</th><th>Behaviour</th><th class="text-end">Projects</th><th class="w-1"></th></tr></thead>
                <tbody <?= $sortAttrs('project_statuses') ?>>
                <?php foreach ($statuses as $s): ?>
                    <tr data-id="<?= (int) $s['id'] ?>">
                        <td><span class="sortable-handle cursor-move text-secondary" title="Drag to reorder"><?= icon('grip-vertical') ?></span></td>
                        <td><?= badge($s['name'], $s['color']) ?></td>
                        <td class="text-secondary"><?= e($s['description'] ?: '—') ?></td>
                        <td>
                            <?php if ($s['assets_released']): ?><span class="badge bg-teal-lt me-1"><?= icon('package-export') ?> Assets released</span><?php endif; ?>
                            <?php if ($s['is_cancelled']): ?><span class="badge bg-red-lt"><?= icon('ban') ?> Cancelled</span><?php endif; ?>
                            <?php if (!$s['assets_released'] && !$s['is_cancelled']): ?><span class="text-secondary small">Holds assets</span><?php endif; ?>
                        </td>
                        <td class="text-end"><span class="badge bg-blue-lt"><?= (int) $s['used'] ?></span></td>
                        <td class="text-nowrap">
                            <button type="button" class="btn btn-sm btn-icon" title="Edit" <?= projects_fill_attrs('#statusModal', [
                                'id' => (int) $s['id'], 'name' => $s['name'], 'color' => $s['color'], 'description' => (string) $s['description'],
                                'assets_released' => (int) $s['assets_released'], 'is_cancelled' => (int) $s['is_cancelled'],
                            ], 'Edit status') ?>><?= icon('edit') ?></button>
                            <?php if (!$s['used']): ?>
                                <?= post_button(url('projects/settings', ['tab' => 'statuses']), '', 'trash', 'btn-sm btn-icon btn-ghost-danger', ['action' => 'status_delete', 'id' => $s['id']], 'Delete the “' . $s['name'] . '” status?') ?>
                            <?php else: ?>
                                <span class="btn btn-sm btn-icon btn-ghost-secondary disabled" title="In use"><?= icon('lock') ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="card-body border-bottom text-secondary small"><?= icon('info-circle') ?> Types switch project features on or off: product order and operations, <?= values_enabled() ? 'finance and ' : '' ?>files are hidden on projects whose type doesn't use them.</div>
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead><tr><th class="w-1"></th><th>Type</th><th>Features</th><th class="text-end">Projects</th><th class="w-1"></th></tr></thead>
                <tbody <?= $sortAttrs('project_types') ?>>
                <?php foreach ($types as $t): ?>
                    <tr data-id="<?= (int) $t['id'] ?>">
                        <td><span class="sortable-handle cursor-move text-secondary" title="Drag to reorder"><?= icon('grip-vertical') ?></span></td>
                        <td><span class="me-2"><?= status_dot($t['color']) ?></span><strong><?= e($t['name']) ?></strong></td>
                        <td>
                            <?= $flag($t['uses_assets'], 'Assets', 'packages') ?>
                            <?php if (values_enabled()): ?><?= $flag($t['uses_finance'], 'Finance', 'coin') ?><?php endif; ?>
                            <?= $flag($t['uses_files'], 'Files', 'paperclip') ?>
                        </td>
                        <td class="text-end"><span class="badge bg-blue-lt"><?= (int) $t['used'] ?></span></td>
                        <td class="text-nowrap">
                            <button type="button" class="btn btn-sm btn-icon" title="Edit" <?= projects_fill_attrs('#typeModal', [
                                'id' => (int) $t['id'], 'name' => $t['name'], 'color' => $t['color'],
                                'uses_assets' => (int) $t['uses_assets'],
                                ...(values_enabled() ? ['uses_finance' => (int) $t['uses_finance']] : []), 'uses_files' => (int) $t['uses_files'],
                            ], 'Edit type') ?>><?= icon('edit') ?></button>
                            <?php if (!$t['used']): ?>
                                <?= post_button(url('projects/settings', ['tab' => 'types']), '', 'trash', 'btn-sm btn-icon btn-ghost-danger', ['action' => 'type_delete', 'id' => $t['id']], 'Delete the “' . $t['name'] . '” type?') ?>
                            <?php else: ?>
                                <span class="btn btn-sm btn-icon btn-ghost-secondary disabled" title="In use"><?= icon('lock') ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php if ($isOperationsTab): ?>
<?php elseif ($isStatusTab): ?>
    <div class="modal modal-blur fade" id="statusModal" tabindex="-1" aria-hidden="true" data-fill-modal>
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" action="<?= e(url('projects/settings', ['tab' => 'statuses'])) ?>" class="modal-content">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="status_save">
                <input type="hidden" name="id" value="<?= e(old('id', '')) ?>">
                <div class="modal-header"><h5 class="modal-title" data-fill-title>Status</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-7"><?= form_input('name', 'Name', '', ['required' => true, 'maxlength' => 120]) ?></div>
                        <div class="col-5"><?= form_color('color', 'Colour') ?></div>
                    </div>
                    <?= form_input('description', 'Description', '', ['maxlength' => 255, 'placeholder' => 'Shown under the status in pickers']) ?>
                    <?= form_switch('assets_released', 'Assets released', false, ['hint' => 'Kit on projects in this status is not reserved and won\'t clash with other bookings.']) ?>
                    <?= form_switch('is_cancelled', 'Counts as cancelled', false, ['hint' => 'Hidden from active project counts and outstanding balances.']) ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-link" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save</button>
                </div>
            </form>
        </div>
    </div>
<?php else: ?>
    <div class="modal modal-blur fade" id="typeModal" tabindex="-1" aria-hidden="true" data-fill-modal>
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" action="<?= e(url('projects/settings', ['tab' => 'types'])) ?>" class="modal-content">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="type_save">
                <input type="hidden" name="id" value="<?= e(old('id', '')) ?>">
                <div class="modal-header"><h5 class="modal-title" data-fill-title>Type</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-7"><?= form_input('name', 'Name', '', ['required' => true, 'maxlength' => 120]) ?></div>
                        <div class="col-5"><?= form_color('color', 'Colour') ?></div>
                    </div>
                    <label class="form-label">Features</label>
                    <div class="row">
                        <div class="col-6"><?= form_switch('uses_assets', 'Assets', true) ?></div>
                        <?php if (values_enabled()): ?><div class="col-6"><?= form_switch('uses_finance', 'Finance', true) ?></div><?php endif; ?>
                        <div class="col-6"><?= form_switch('uses_files', 'Files', true) ?></div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-link" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save</button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>
<?= projects_modal_fill_script() ?>
