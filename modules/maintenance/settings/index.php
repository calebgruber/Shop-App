<?php
defined('APP_ROOT') || exit;
require_perm('maintenance.settings');
require_once __DIR__ . '/../_lib.php';

if (is_post()) {
    $action = input('action');
    if ($action === 'save') {
        $id = id_in('id');
        $data = [
            'name'      => str_in('name', 120),
            'color'     => color_in('color', '#f76707'),
            'is_closed' => bool_in('is_closed'),
        ];
        if ($data['name'] === '') {
            flash('danger', 'Please enter a status name.');
            redirect('maintenance/settings');
        }
        if ($id) {
            DB::one('SELECT id FROM maintenance_statuses WHERE id = ?', [$id]) ?? abort(404);
            DB::update('maintenance_statuses', $data, ['id' => $id]);
            audit('maintenance_status.update', 'maintenance_status', $id, $data);
            flash('success', 'Status saved.');
        } else {
            $data['sort_order'] = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM maintenance_statuses');
            $id = DB::insert('maintenance_statuses', $data);
            audit('maintenance_status.create', 'maintenance_status', $id, $data);
            flash('success', 'Status added.');
        }
        redirect('maintenance/settings');
    }
    if ($action === 'delete') {
        $id = id_in('id') ?? abort(400);
        $status = DB::one('SELECT * FROM maintenance_statuses WHERE id = ?', [$id]) ?? abort(404);
        if ((int) DB::value('SELECT COUNT(*) FROM maintenance_jobs WHERE status_id = ?', [$id]) > 0) {
            flash('warning', 'That status is used by jobs and cannot be deleted.');
            redirect('maintenance/settings');
        }
        DB::delete('maintenance_statuses', ['id' => $id]);
        audit('maintenance_status.delete', 'maintenance_status', $id, ['name' => $status['name']]);
        flash('success', 'Status deleted.');
        redirect('maintenance/settings');
    }
    abort(400);
}

page([
    'title'   => 'Maintenance settings',
    'actions' => '<a href="#" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#status-modal-new">' . icon('plus') . ' New status</a>',
]);

$statuses = DB::all(
    'SELECT s.*, (SELECT COUNT(*) FROM maintenance_jobs j WHERE j.status_id = s.id) AS job_count,
            (SELECT COUNT(*) FROM maintenance_jobs j WHERE j.status_id = s.id AND j.deleted_at IS NULL) AS live_count
       FROM maintenance_statuses s ORDER BY s.sort_order, s.name'
);

$modal = function (?array $s): string {
    $key = $s ? (string) $s['id'] : 'new';
    ob_start(); ?>
    <div class="modal modal-blur fade" id="status-modal-<?= e($key) ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" action="<?= e(url('maintenance/settings')) ?>" class="modal-content">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <?php if ($s): ?><input type="hidden" name="id" value="<?= (int) $s['id'] ?>"><?php endif; ?>
                <div class="modal-header">
                    <h5 class="modal-title"><?= $s ? 'Edit status' : 'New status' ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?= maint_uniq_ids(
                        form_input('name', 'Name', $s['name'] ?? '', ['required' => true, 'maxlength' => 120])
                        . form_color('color', 'Colour', $s['color'] ?? '#f76707')
                        . form_switch('is_closed', 'Closes the job', $s['is_closed'] ?? 0, ['hint' => 'Jobs in this status count as finished and stop flagging/blocking assets.']),
                        $key
                    ) ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-link link-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary ms-auto"><?= icon('device-floppy') ?> Save</button>
                </div>
            </form>
        </div>
    </div>
    <?php return (string) ob_get_clean();
};
?>
<div class="row row-cards">
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title"><?= icon('list-check', 'me-2') ?>Job statuses</h3>
                <div class="card-actions text-secondary small"><?= icon('grip-vertical') ?> Drag to reorder</div>
            </div>
            <?php if (!$statuses): ?>
                <div class="card-body"><?= empty_state('No statuses', 'Add the stages a maintenance job moves through.', 'list-check') ?></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table">
                        <thead><tr><th class="w-1"></th><th>Name</th><th>Type</th><th class="text-end">Jobs</th><th class="w-1"></th></tr></thead>
                        <tbody data-sortable data-sort-url="<?= e(url('sort')) ?>" data-sort-table="maintenance_statuses">
                        <?php foreach ($statuses as $s): ?>
                            <tr data-id="<?= (int) $s['id'] ?>">
                                <td class="w-1"><span class="sortable-handle cursor-move text-secondary"><?= icon('grip-vertical') ?></span></td>
                                <td><?= status_dot($s['color']) ?> <span class="ms-1 fw-bold"><?= e($s['name']) ?></span></td>
                                <td><?= $s['is_closed'] ? '<span class="badge bg-green-lt">' . icon('lock', 'me-1') . 'Closed</span>' : '<span class="badge bg-orange-lt">' . icon('lock-open', 'me-1') . 'Open</span>' ?></td>
                                <td class="text-end"><a href="<?= e(url('maintenance/jobs', ['state' => 'all', 'status' => $s['id']])) ?>" class="badge bg-primary-lt"><?= (int) $s['live_count'] ?></a></td>
                                <td class="text-nowrap">
                                    <div class="btn-list flex-nowrap">
                                        <a href="#" class="btn btn-sm btn-icon" data-bs-toggle="modal" data-bs-target="#status-modal-<?= (int) $s['id'] ?>" title="Edit"><?= icon('edit') ?></a>
                                        <?php if ((int) $s['job_count'] === 0): ?>
                                            <?= post_button(url('maintenance/settings'), '', 'trash', 'btn-sm btn-icon btn-outline-danger', ['action' => 'delete', 'id' => $s['id']], 'Delete the status “' . $s['name'] . '”?') ?>
                                        <?php else: ?>
                                            <span class="btn btn-sm btn-icon disabled" title="In use"><?= icon('trash') ?></span>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-body">
                <h3 class="card-title"><?= icon('info-circle', 'me-2') ?>How statuses work</h3>
                <ul class="list-unstyled space-y-2 text-secondary mb-0">
                    <li><?= icon('lock-open', 'me-1 text-orange') ?> <strong>Open</strong> statuses keep a job on the board and flag/block its assets.</li>
                    <li><?= icon('lock', 'me-1 text-green') ?> <strong>Closed</strong> statuses finish the job and release the assets.</li>
                    <li><?= icon('grip-vertical', 'me-1') ?> The order here is the order used in pickers and charts.</li>
                    <li><?= icon('trash', 'me-1 text-danger') ?> Statuses can only be deleted while no job uses them.</li>
                </ul>
            </div>
        </div>
    </div>
</div>
<?= $modal(null) ?>
<?php foreach ($statuses as $s): ?><?= $modal($s) ?><?php endforeach; ?>
