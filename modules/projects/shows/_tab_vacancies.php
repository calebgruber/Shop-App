<?php
/** @var array $project @var int $pid @var string $here */
defined('APP_ROOT') || exit;

$canCrew = can('projects.crew');
$vacancies = DB::all(
    "SELECT v.*,
            (SELECT COUNT(*) FROM crew_applications a WHERE a.vacancy_id = v.id) AS n_apps,
            (SELECT COUNT(*) FROM crew_applications a WHERE a.vacancy_id = v.id AND a.status = 'accepted') AS n_accepted
       FROM crew_vacancies v WHERE v.project_id = ? ORDER BY v.sort_order, v.id",
    [$pid]
);
$apps = [];
if ($vacancies && $canCrew) {
    foreach (DB::all(
        'SELECT a.*, u.first_name, u.last_name, u.color, u.email FROM crew_applications a
           JOIN crew_vacancies v ON v.id = a.vacancy_id JOIN users u ON u.id = a.user_id
          WHERE v.project_id = ? ORDER BY a.created_at',
        [$pid]
    ) as $a) {
        $apps[$a['vacancy_id']][] = $a;
    }
}
$newData = ['vacancy_id' => '', 'role_name' => '', 'description' => '', 'slots' => 1, 'deadline[date]' => '', 'deadline[time]' => '', 'is_open' => 1];
?>
<?php if ($canCrew): ?>
    <div class="card-body border-bottom d-flex align-items-center">
        <div class="text-secondary">Post roles for this project — team members can apply from the <a href="<?= e(url('projects/vacancies')) ?>">vacancies board</a>.</div>
        <button type="button" class="btn btn-primary ms-auto" <?= projects_fill_attrs('#vacancyModal', $newData, 'New vacancy') ?>><?= icon('plus') ?> New vacancy</button>
    </div>
<?php endif; ?>

<?php if (!$vacancies): ?>
    <div class="card-body"><?= empty_state('No vacancies', 'Create a vacancy to recruit crew for this project.', 'user-search') ?></div>
<?php else: ?>
    <div class="list-group list-group-flush" <?= $canCrew ? 'data-sortable data-sort-url="' . e(url('sort')) . '" data-sort-table="crew_vacancies" data-sort-scope="' . $pid . '"' : '' ?>>
        <?php foreach ($vacancies as $v):
            $expired = $v['deadline'] && strtotime($v['deadline']) < time();
            $open = $v['is_open'] && !$expired;
        ?>
            <div class="list-group-item" data-id="<?= (int) $v['id'] ?>">
                <div class="d-flex align-items-start">
                    <?php if ($canCrew): ?><span class="sortable-handle cursor-move text-secondary me-2 mt-1" title="Drag to reorder"><?= icon('grip-vertical') ?></span><?php endif; ?>
                    <div class="flex-fill">
                        <div class="d-flex align-items-center flex-wrap gap-2">
                            <strong><?= e($v['role_name']) ?></strong>
                            <?= $open ? badge('Open', '#2fb344') : ($expired && $v['is_open'] ? badge('Deadline passed', '#f59f00') : badge('Closed', '#868e96')) ?>
                            <span class="text-secondary small"><?= (int) $v['n_accepted'] ?> / <?= (int) $v['slots'] ?> filled</span>
                            <?php if ($v['deadline']): ?><span class="text-secondary small"><?= icon('clock') ?> Apply by <?= e(fmt_date($v['deadline'], true)) ?></span><?php endif; ?>
                        </div>
                        <?php if ($v['description']): ?><div class="text-secondary mt-1"><?= nl2br_e($v['description']) ?></div><?php endif; ?>
                        <div class="progress progress-sm mt-2" style="max-width:16rem">
                            <div class="progress-bar bg-green" style="width: <?= min(100, round($v['n_accepted'] / max(1, $v['slots']) * 100)) ?>%"></div>
                        </div>
                    </div>
                    <?php if ($canCrew): ?>
                        <div class="btn-list flex-nowrap ms-2">
                            <button type="button" class="btn btn-sm btn-icon" title="Edit" <?= projects_fill_attrs('#vacancyModal', [
                                'vacancy_id' => (int) $v['id'], 'role_name' => $v['role_name'], 'description' => (string) $v['description'],
                                'slots' => (int) $v['slots'], 'deadline[date]' => $v['deadline'] ? substr($v['deadline'], 0, 10) : '',
                                'deadline[time]' => $v['deadline'] ? substr($v['deadline'], 11, 5) : '',
                                'is_open' => (int) $v['is_open'],
                            ], 'Edit vacancy') ?>><?= icon('edit') ?></button>
                            <?= post_button($here, '', $v['is_open'] ? 'lock' : 'lock-open', 'btn-sm btn-icon', ['action' => 'vacancy_toggle', 'vacancy_id' => $v['id'], 'tab' => 'vacancies'], null) ?>
                            <?= post_button($here, '', 'trash', 'btn-sm btn-icon btn-ghost-danger', ['action' => 'vacancy_delete', 'vacancy_id' => $v['id'], 'tab' => 'vacancies'], 'Delete this vacancy and its applications?') ?>
                        </div>
                    <?php endif; ?>
                </div>

                <?php if ($canCrew): ?>
                    <div class="mt-3 ms-md-4">
                        <?php if (empty($apps[$v['id']])): ?>
                            <div class="text-secondary small"><?= icon('inbox') ?> No applications yet.</div>
                        <?php else: ?>
                            <div class="table-responsive">
                                <table class="table table-sm table-vcenter mb-0">
                                    <tbody>
                                    <?php foreach ($apps[$v['id']] as $a): ?>
                                        <tr>
                                            <td class="w-25"><div class="d-flex align-items-center"><?= avatar($a, 'xs') ?><span class="ms-2"><?= e(full_name($a)) ?></span></div></td>
                                            <td class="text-secondary small"><?= $a['message'] ? nl2br_e($a['message']) : '<em>No message</em>' ?></td>
                                            <td class="text-secondary small text-nowrap"><?= e(time_ago($a['created_at'])) ?></td>
                                            <td class="w-1"><?= projects_application_badge($a['status']) ?></td>
                                            <td class="w-1 text-nowrap">
                                                <?php if ($a['status'] !== 'accepted'): ?>
                                                    <?= post_button($here, 'Accept', 'check', 'btn-sm btn-success', ['action' => 'app_accept', 'application_id' => $a['id'], 'tab' => 'vacancies'], null) ?>
                                                <?php endif; ?>
                                                <?php if ($a['status'] === 'pending'): ?>
                                                    <?= post_button($here, 'Decline', 'x', 'btn-sm btn-outline-danger', ['action' => 'app_decline', 'application_id' => $a['id'], 'tab' => 'vacancies'], 'Decline this application?') ?>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($canCrew): ?>
    <div class="modal modal-blur fade" id="vacancyModal" tabindex="-1" aria-hidden="true" data-fill-modal>
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" action="<?= e($here) ?>" class="modal-content">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="vacancy_save">
                <input type="hidden" name="tab" value="vacancies">
                <input type="hidden" name="vacancy_id" value="<?= e(old('vacancy_id', '')) ?>">
                <div class="modal-header"><h5 class="modal-title" data-fill-title>New vacancy</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <?= form_input('role_name', 'Role', '', ['required' => true, 'maxlength' => 120, 'placeholder' => 'e.g. Lighting technician']) ?>
                    <?= form_textarea('description', 'Description', '', ['rows' => 3, 'placeholder' => 'Call times, skills required, pay…']) ?>
                    <div class="row">
                        <div class="col-4"><?= form_input('slots', 'Slots', '1', ['type' => 'number', 'min' => '1', 'max' => '100', 'required' => true]) ?></div>
                        <div class="col-8"><?= form_datetime('deadline', 'Apply by', '', ['hint' => 'Optional']) ?></div>
                    </div>
                    <?= form_switch('is_open', 'Open for applications', true) ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-link" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save vacancy</button>
                </div>
            </form>
        </div>
    </div>
<?php endif; ?>
