<?php
defined('APP_ROOT') || exit;

page([
    'title'   => 'Clients',
    'actions' => can('clients.manage') ? btn('New client', url('projects/clients/new'), 'plus') : '',
]);

$q = trim((string) query('q', ''));
$archived = query('archived') === '1';
$where = ['c.archived = :archived'];
$params = ['archived' => $archived ? 1 : 0];
if ($q !== '') {
    $where[] = '(c.name LIKE :q1 OR c.contact LIKE :q2 OR c.email LIKE :q3)';
    $params += ['q1' => DB::like($q), 'q2' => DB::like($q), 'q3' => DB::like($q)];
}
$w = 'WHERE ' . implode(' AND ', $where);
$sort = sort_sql(['name' => 'c.name', 'contact' => 'c.contact', 'projects' => 'project_count', 'created' => 'c.created_at'], 'name');
$p = paginate(
    "SELECT COUNT(*) FROM clients c $w",
    "SELECT c.*, (SELECT COUNT(*) FROM projects p WHERE p.client_id = c.id AND p.deleted_at IS NULL) AS project_count FROM clients c $w {$sort[0]}",
    $params
);
?>
<div class="card">
    <div class="card-header">
        <form method="get" class="d-flex gap-2 w-100" data-no-loader>
            <div class="input-icon flex-fill">
                <span class="input-icon-addon"><?= icon('search') ?></span>
                <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search clients…">
            </div>
            <select name="archived" class="form-select w-auto" data-submit-on-change="1">
                <option value="0" <?= $archived ? '' : 'selected' ?>>Active</option>
                <option value="1" <?= $archived ? 'selected' : '' ?>>Archived</option>
            </select>
            <button class="btn" type="submit"><?= icon('filter') ?> Filter</button>
        </form>
    </div>
    <?php if (!$p['rows']): ?>
        <div class="card-body"><?= empty_state('No clients found', $q ? 'Try a different search.' : 'Add your first client to get started.', 'building-store', can('clients.manage') ? btn('New client', url('projects/clients/new'), 'plus') : '') ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table table-hover">
                <thead><tr>
                    <?= sort_th('Name', 'name', $sort) ?>
                    <?= sort_th('Contact', 'contact', $sort) ?>
                    <th>Email / phone</th>
                    <?= sort_th('Projects', 'projects', $sort, 'text-end') ?>
                    <th class="w-1"></th>
                </tr></thead>
                <tbody>
                <?php foreach ($p['rows'] as $c): ?>
                    <tr>
                        <td><a href="<?= e(url('projects/clients/' . $c['id'])) ?>" class="d-flex align-items-center text-reset">
                            <span class="avatar avatar-sm me-2"><?= e(initials($c['name'])) ?></span><?= e($c['name']) ?></a></td>
                        <td><?= e($c['contact']) ?></td>
                        <td class="text-secondary"><?= e($c['email']) ?><?= $c['email'] && $c['phone'] ? '<br>' : '' ?><?= e($c['phone']) ?></td>
                        <td class="text-end"><span class="badge bg-blue-lt"><?= (int) $c['project_count'] ?></span></td>
                        <td><?= btn('Open', url('projects/clients/' . $c['id']), '', 'btn-sm') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pagination($p) ?>
    <?php endif; ?>
</div>
