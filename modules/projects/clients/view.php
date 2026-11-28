<?php
defined('APP_ROOT') || exit;

$client = DB::one('SELECT * FROM clients WHERE id = ?', [route_id()]) ?? abort(404);

if (is_post() && input('action') === 'delete') {
    require_perm('clients.manage');
    if ((int) DB::value('SELECT COUNT(*) FROM projects WHERE client_id = ? AND deleted_at IS NULL', [$client['id']]) > 0) {
        DB::update('clients', ['archived' => 1], ['id' => $client['id']]);
        audit('client.archive', 'client', $client['id']);
        flash('info', 'Client has projects so it was archived instead of deleted.');
        redirect('projects/clients/' . $client['id']);
    }
    DB::delete('clients', ['id' => $client['id']]);
    audit('client.delete', 'client', $client['id'], ['name' => $client['name']]);
    flash('success', 'Client deleted.');
    redirect('projects/clients');
}

$tab = enum_in('tab', ['projects', 'files'], 'projects', 'get');
$actions = '';
if (can('clients.manage')) {
    $actions = btn('Edit', url('projects/clients/' . $client['id'] . '/edit'), 'edit', 'btn-primary')
        . ' ' . post_button(url('projects/clients/' . $client['id']), 'Delete', 'trash', 'btn-outline-danger', ['action' => 'delete'], 'Delete this client?');
}
page([
    'title'    => $client['name'],
    'back'     => url('projects/clients'),
    'actions'  => '<div class="btn-list">' . $actions . '</div>',
]);
$projects = DB::all(
    'SELECT p.id, p.name, p.start_at, p.end_at, s.name AS status, s.color AS status_color
       FROM projects p LEFT JOIN project_statuses s ON s.id = p.status_id
      WHERE p.client_id = ? AND p.deleted_at IS NULL ORDER BY p.start_at DESC',
    [$client['id']]
);
?>
<div class="row row-cards">
    <div class="col-lg-4">
        <div class="card">
            <div class="card-body text-center">
                <span class="avatar avatar-xl mb-3"><?= e(initials($client['name'])) ?></span>
                <h3 class="m-0"><?= e($client['name']) ?></h3>
                <?php if ($client['archived']): ?><div class="mt-2"><?= badge('Archived', '#868e96') ?></div><?php endif; ?>
            </div>
            <div class="list-group list-group-flush">
                <?php if ($client['contact']): ?><div class="list-group-item"><?= icon('user', 'me-2') ?><?= e($client['contact']) ?></div><?php endif; ?>
                <?php if ($client['email']): ?><a class="list-group-item" data-no-loader href="mailto:<?= e($client['email']) ?>"><?= icon('mail', 'me-2') ?><?= e($client['email']) ?></a><?php endif; ?>
                <?php if ($client['phone']): ?><a class="list-group-item" data-no-loader href="tel:<?= e($client['phone']) ?>"><?= icon('phone', 'me-2') ?><?= e($client['phone']) ?></a><?php endif; ?>
                <?php if ($client['website']): ?><a class="list-group-item" target="_blank" rel="noopener" href="<?= e($client['website']) ?>"><?= icon('world', 'me-2') ?><?= e($client['website']) ?></a><?php endif; ?>
                <?php if ($client['address']): ?><div class="list-group-item"><?= icon('map-pin', 'me-2') ?><?= nl2br_e($client['address']) ?></div><?php endif; ?>
            </div>
            <?php if ($client['notes']): ?><div class="card-body border-top text-secondary"><?= nl2br_e($client['notes']) ?></div><?php endif; ?>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <?= tabs([
                    'projects' => ['label' => 'Projects', 'url' => url_with(['tab' => 'projects']), 'icon' => 'confetti', 'badge' => count($projects)],
                    'files'    => ['label' => 'Files', 'url' => url_with(['tab' => 'files']), 'icon' => 'paperclip'],
                ], $tab) ?>
            </div>
            <?php if ($tab === 'files'): ?>
                <div class="card-body"><?= files_panel('client', (int) $client['id']) ?></div>
            <?php elseif (!$projects): ?>
                <div class="card-body"><?= empty_state('No projects yet', 'Projects for this client will be listed here.', 'confetti') ?></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table">
                        <thead><tr><th>Project</th><th>Dates</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php foreach ($projects as $p): ?>
                            <tr>
                                <td><a href="<?= e(url('projects/shows/' . $p['id'])) ?>"><?= e($p['name']) ?></a></td>
                                <td class="text-secondary"><?= e(fmt_date($p['start_at'])) ?> – <?= e(fmt_date($p['end_at'])) ?></td>
                                <td><?= badge($p['status'], $p['status_color']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
