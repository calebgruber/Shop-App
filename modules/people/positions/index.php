<?php
defined('APP_ROOT') || exit;
require_perm('training.manage');
require_once __DIR__ . '/../_lib.php';

if (is_post()) {
    $action = input('action');
    if ($action === 'save') {
        $id = id_in('id');
        $data = [
            'name'        => str_in('name', 120),
            'description' => str_in('description', 255) ?: null,
            'color'       => color_in('color', '#d6336c'),
        ];
        if ($data['name'] === '') {
            flash('danger', 'Please enter a position name.');
            redirect('people/positions');
        }
        if ($id) {
            DB::one('SELECT id FROM positions WHERE id = ?', [$id]) ?? abort(404);
            DB::update('positions', $data, ['id' => $id]);
            audit('position.update', 'position', $id, $data);
            flash('success', 'Position saved.');
        } else {
            $data['sort_order'] = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM positions');
            $id = DB::insert('positions', $data);
            audit('position.create', 'position', $id, $data);
            flash('success', 'Position added.');
        }
        redirect('people/positions');
    }
    if ($action === 'delete') {
        $id = id_in('id') ?? abort(400);
        $pos = DB::one('SELECT * FROM positions WHERE id = ?', [$id]) ?? abort(404);
        DB::transaction(function () use ($id) {
            DB::run('DELETE FROM user_positions WHERE position_id = ?', [$id]);
            DB::delete('positions', ['id' => $id]);
        });
        audit('position.delete', 'position', $id, ['name' => $pos['name']]);
        flash('success', 'Position deleted.');
        redirect('people/positions');
    }
    abort(400);
}

$positions = DB::all('SELECT p.*, (SELECT COUNT(*) FROM user_positions up JOIN users u ON u.id = up.user_id AND u.deleted_at IS NULL WHERE up.position_id = p.id) AS members FROM positions p ORDER BY p.sort_order, p.name');
$holders = [];
foreach (DB::all('SELECT up.position_id, u.id, u.first_name, u.last_name, u.color FROM user_positions up JOIN users u ON u.id = up.user_id AND u.deleted_at IS NULL ORDER BY u.first_name, u.last_name') as $r) {
    $holders[(int) $r['position_id']][] = $r;
}

page([
    'title'    => 'Positions',
    'subtitle' => 'Roles people can hold on crews',
    'menu'     => 'positions',
    'actions'  => '<a href="#" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#position-modal-new">' . icon('plus') . ' New position</a>',
]);

$modal = function (?array $p): string {
    $key = $p ? (string) $p['id'] : 'new';
    ob_start(); ?>
    <div class="modal modal-blur fade" id="position-modal-<?= e($key) ?>" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form method="post" action="<?= e(url('people/positions')) ?>" class="modal-content">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save">
                <?php if ($p): ?><input type="hidden" name="id" value="<?= (int) $p['id'] ?>"><?php endif; ?>
                <div class="modal-header">
                    <h5 class="modal-title"><?= $p ? 'Edit position' : 'New position' ?></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?= people_uniq_ids(
                        form_input('name', 'Name', $p['name'] ?? '', ['required' => true, 'maxlength' => 120])
                        . form_input('description', 'Description', $p['description'] ?? '', ['maxlength' => 255])
                        . form_color('color', 'Colour', $p['color'] ?? '#d6336c'),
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
<div class="card">
    <div class="card-header">
        <h3 class="card-title"><?= icon('id-badge-2', 'me-2') ?>All positions</h3>
        <div class="card-actions text-secondary small"><?= icon('grip-vertical') ?> Drag to reorder</div>
    </div>
    <?php if (!$positions): ?>
        <div class="card-body"><?= empty_state('No positions yet', 'Positions describe what people can do on a crew, e.g. “Lighting tech”.', 'id-badge-2', '<a href="#" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#position-modal-new">' . icon('plus') . ' Add the first position</a>') ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead><tr><th class="w-1"></th><th>Position</th><th>Members</th><th class="w-1"></th></tr></thead>
                <tbody data-sortable data-sort-url="<?= e(url('sort')) ?>" data-sort-table="positions">
                <?php foreach ($positions as $p): $list = $holders[$p['id']] ?? []; ?>
                    <tr data-id="<?= (int) $p['id'] ?>">
                        <td><span class="sortable-handle cursor-move text-secondary"><?= icon('grip-vertical') ?></span></td>
                        <td>
                            <div class="d-flex align-items-center">
                                <span class="avatar avatar-sm rounded me-2" style="background-color:<?= hex_color($p['color']) ?>22;color:<?= hex_color($p['color']) ?>"><?= icon('id-badge-2') ?></span>
                                <div>
                                    <div class="fw-bold"><?= e($p['name']) ?></div>
                                    <?php if ($p['description']): ?><div class="text-secondary small"><?= e($p['description']) ?></div><?php endif; ?>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <?php if ($list): ?>
                                    <div class="avatar-list avatar-list-stacked">
                                        <?php foreach (array_slice($list, 0, 6) as $u): ?><?= people_avatar_link($u, 'sm') ?><?php endforeach; ?>
                                        <?php if (count($list) > 6): ?><span class="avatar avatar-sm rounded">+<?= count($list) - 6 ?></span><?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <a href="<?= e(url('people/directory', ['position' => $p['id']])) ?>" class="badge bg-pink-lt"><?= (int) $p['members'] ?> <?= (int) $p['members'] === 1 ? 'member' : 'members' ?></a>
                            </div>
                        </td>
                        <td>
                            <div class="btn-list flex-nowrap">
                                <a href="#" class="btn btn-sm btn-icon" data-bs-toggle="modal" data-bs-target="#position-modal-<?= (int) $p['id'] ?>" title="Edit"><?= icon('edit') ?></a>
                                <?= post_button(url('people/positions'), '', 'trash', 'btn-sm btn-icon btn-outline-danger', ['action' => 'delete', 'id' => $p['id']], 'Delete the position “' . $p['name'] . '”' . ($p['members'] ? ' and remove it from ' . $p['members'] . ' people' : '') . '?') ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?= $modal(null) ?>
<?php foreach ($positions as $p): ?><?= $modal($p) ?><?php endforeach; ?>
