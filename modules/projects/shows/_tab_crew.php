<?php
/** @var array $project @var int $pid @var string $here */
defined('APP_ROOT') || exit;

$canCrew = can('projects.crew');
$crew = DB::all(
    'SELECT pc.*, u.first_name, u.last_name, u.color, u.email, u.phone
       FROM project_crew pc LEFT JOIN users u ON u.id = pc.user_id
      WHERE pc.project_id = ? ORDER BY pc.sort_order, pc.id',
    [$pid]
);
$roles = DB::pairs(
    'SELECT DISTINCT role_name, role_name FROM project_crew WHERE role_name IS NOT NULL AND role_name <> \'\' ORDER BY role_name LIMIT 200'
);
?>
<?php if (!$crew): ?>
    <div class="card-body"><?= empty_state('No crew yet', $canCrew ? 'Add team members below, or post a vacancy for people to apply.' : 'Crew assigned to this project will be listed here.', 'users') ?></div>
<?php else: ?>
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead><tr><?php if ($canCrew): ?><th class="w-1"></th><?php endif; ?><th>Person</th><th>Role</th><th>Contact</th><th>Comment</th><th class="w-1"></th></tr></thead>
            <tbody <?= $canCrew ? 'data-sortable data-sort-url="' . e(url('sort')) . '" data-sort-table="project_crew" data-sort-scope="' . $pid . '"' : '' ?>>
            <?php foreach ($crew as $c): ?>
                <tr data-id="<?= (int) $c['id'] ?>">
                    <?php if ($canCrew): ?><td><span class="sortable-handle cursor-move text-secondary" title="Drag to reorder"><?= icon('grip-vertical') ?></span></td><?php endif; ?>
                    <td>
                        <div class="d-flex align-items-center">
                            <?= $c['user_id'] ? avatar($c) : avatar(['first_name' => $c['external_name'], 'color' => '#868e96']) ?>
                            <div class="ms-2">
                                <?php if ($c['user_id']): ?>
                                    <span class="fw-medium"><?= e(full_name($c)) ?></span>
                                <?php else: ?>
                                    <span class="fw-medium"><?= e($c['external_name']) ?></span> <?= badge('External', '#868e96') ?>
                                <?php endif; ?>
                            </div>
                        </div>
                    </td>
                    <td><?= $c['role_name'] ? badge($c['role_name'], '#066fd1') : '<span class="text-secondary">—</span>' ?></td>
                    <td class="small">
                        <?php if (!empty($c['email'])): ?><a href="mailto:<?= e($c['email']) ?>" class="text-secondary d-block"><?= icon('mail') ?> <?= e($c['email']) ?></a><?php endif; ?>
                        <?php if (!empty($c['phone'])): ?><a href="tel:<?= e($c['phone']) ?>" class="text-secondary d-block"><?= icon('phone') ?> <?= e($c['phone']) ?></a><?php endif; ?>
                    </td>
                    <td class="text-secondary small"><?= e($c['comment']) ?></td>
                    <td>
                        <?php if ($canCrew): ?>
                            <?= post_button($here, '', 'x', 'btn-sm btn-icon btn-ghost-danger', ['action' => 'crew_remove', 'crew_id' => $c['id'], 'tab' => 'crew'], 'Remove this person from the crew?') ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php if ($canCrew): ?>
    <div class="card-footer">
        <h4 class="mb-3"><?= icon('user-plus', 'me-1') ?>Add crew member</h4>
        <form method="post" action="<?= e($here) ?>" class="row g-2">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="crew_add">
            <input type="hidden" name="tab" value="crew">
            <div class="col-md-3"><?= form_select('user_id', 'Team member', options_users(), null, ['empty' => '— Choose user —', 'wrap_class' => 'mb-0']) ?></div>
            <div class="col-md-3"><?= form_input('external_name', 'or external name', '', ['maxlength' => 190, 'placeholder' => 'Freelancer name', 'wrap_class' => 'mb-0']) ?></div>
            <div class="col-md-2"><?= form_select('role_name', 'Role', $roles, null, ['create' => true, 'empty' => '', 'placeholder' => 'e.g. Sound No.1', 'wrap_class' => 'mb-0']) ?></div>
            <div class="col-md-3"><?= form_input('comment', 'Comment', '', ['wrap_class' => 'mb-0']) ?></div>
            <div class="col-md-1 d-flex align-items-end"><button type="submit" class="btn btn-primary w-100" title="Add"><?= icon('plus') ?></button></div>
        </form>
    </div>
<?php endif; ?>
