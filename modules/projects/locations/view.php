<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$location = DB::one(
    'SELECT l.*, pl.name AS parent_name, c.name AS client_name FROM locations l
  LEFT JOIN locations pl ON pl.id = l.parent_id LEFT JOIN clients c ON c.id = l.client_id WHERE l.id = ?',
    [route_id()]
) ?? abort(404);
$lid = (int) $location['id'];
$canManage = can('locations.manage');

if (is_post()) {
    require_perm('locations.manage');
    $action = enum_in('action', ['delete', 'archive', 'unarchive']) ?? abort(400);
    if ($action !== 'delete') {
        DB::update('locations', ['archived' => $action === 'archive' ? 1 : 0], ['id' => $lid]);
        audit('location.' . $action, 'location', $lid);
        flash('success', $action === 'archive' ? 'Location archived.' : 'Location restored.');
        redirect('projects/locations/' . $lid);
    }
    $inUse = (int) DB::value('SELECT COUNT(*) FROM projects WHERE location_id = ? AND deleted_at IS NULL', [$lid])
        + (int) DB::value('SELECT COUNT(*) FROM locations WHERE parent_id = ?', [$lid]);
    if ($inUse > 0) {
        DB::update('locations', ['archived' => 1], ['id' => $lid]);
        audit('location.archive', 'location', $lid);
        flash('info', 'Location has projects or sub-locations so it was archived instead of deleted.');
        redirect('projects/locations/' . $lid);
    }
    DB::delete('locations', ['id' => $lid]);
    audit('location.delete', 'location', $lid, ['name' => $location['name']]);
    flash('success', 'Location deleted.');
    redirect('projects/locations');
}

$byId = array_column(DB::all('SELECT id, name, parent_id FROM locations'), null, 'id');
$path = projects_location_path($lid, $byId);
$tab = enum_in('tab', ['projects', 'children', 'files'], 'projects', 'get');

$actions = '';
if ($canManage) {
    $actions = btn('Edit', url('projects/locations/' . $lid . '/edit'), 'edit', 'btn-primary')
        . ' <div class="dropdown d-inline-block"><button class="btn btn-icon" data-bs-toggle="dropdown" aria-label="More">' . icon('dots-vertical') . '</button>'
        . '<div class="dropdown-menu dropdown-menu-end">'
        . '<a class="dropdown-item" href="' . e(url('projects/locations/new', ['parent' => $lid, 'client' => $location['client_id']])) . '">' . icon('plus', 'dropdown-item-icon') . 'Add sub-location</a>'
        . '<form method="post" action="' . e(url('projects/locations/' . $lid)) . '">' . csrf_field()
        . '<input type="hidden" name="action" value="' . ($location['archived'] ? 'unarchive' : 'archive') . '">'
        . '<button class="dropdown-item">' . icon($location['archived'] ? 'archive-off' : 'archive', 'dropdown-item-icon') . ($location['archived'] ? 'Unarchive' : 'Archive') . '</button></form>'
        . '<div class="dropdown-divider"></div>'
        . '<form method="post" action="' . e(url('projects/locations/' . $lid)) . '" data-confirm="Delete this location?">' . csrf_field()
        . '<input type="hidden" name="action" value="delete"><button class="dropdown-item text-danger">' . icon('trash', 'dropdown-item-icon') . 'Delete</button></form>'
        . '</div></div>';
}
page([
    'title'    => $location['name'],
    'pretitle' => $path !== $location['name'] ? $path : 'Location',
    'back'     => url('projects/locations'),
    'actions'  => '<div class="btn-list">' . $actions . '</div>',
]);

$projects = DB::all(
    'SELECT p.id, p.name, p.start_at, p.end_at, p.archived, s.name AS status, s.color AS status_color, c.name AS client_name
       FROM projects p LEFT JOIN project_statuses s ON s.id = p.status_id LEFT JOIN clients c ON c.id = p.client_id
      WHERE p.location_id = ? AND p.deleted_at IS NULL ORDER BY p.start_at DESC',
    [$lid]
);
$children = DB::all(
    'SELECT l.*, (SELECT COUNT(*) FROM projects p WHERE p.location_id = l.id AND p.deleted_at IS NULL) AS project_count
       FROM locations l WHERE l.parent_id = ? ORDER BY l.archived, l.name',
    [$lid]
);
$upcoming = count(array_filter($projects, fn ($p) => $p['end_at'] && strtotime($p['end_at']) >= time()));
?>
<div class="row row-cards">
    <div class="col-lg-4">
        <div class="card">
            <div class="card-body text-center">
                <span class="avatar avatar-xl mb-3 bg-blue-lt"><?= icon($location['parent_id'] ? 'door' : 'building', 'icon-lg') ?></span>
                <h3 class="m-0"><?= e($location['name']) ?></h3>
                <?php if ($location['parent_id']): ?><div class="text-secondary mt-1">inside <a href="<?= e(url('projects/locations/' . $location['parent_id'])) ?>"><?= e($location['parent_name']) ?></a></div><?php endif; ?>
                <?php if ($location['archived']): ?><div class="mt-2"><?= badge('Archived', '#868e96') ?></div><?php endif; ?>
            </div>
            <div class="list-group list-group-flush">
                <?php if ($location['client_id']): ?><a class="list-group-item" href="<?= e(url('projects/clients/' . $location['client_id'])) ?>"><?= icon('building-store', 'me-2') ?><?= e($location['client_name']) ?></a><?php endif; ?>
                <?php if ($location['phone']): ?><a class="list-group-item" data-no-loader href="tel:<?= e($location['phone']) ?>"><?= icon('phone', 'me-2') ?><?= e($location['phone']) ?></a><?php endif; ?>
                <?php if ($location['address']): ?>
                    <div class="list-group-item"><?= icon('map-pin', 'me-2') ?><?= nl2br_e($location['address']) ?>
                        <div class="mt-1"><a class="small" target="_blank" rel="noopener" href="https://www.openstreetmap.org/search?query=<?= e(rawurlencode(str_replace(["\r", "\n"], ' ', $location['address']))) ?>"><?= icon('external-link') ?> Open map</a></div>
                    </div>
                <?php endif; ?>
            </div>
            <?php if ($location['notes']): ?><div class="card-body border-top text-secondary"><?= nl2br_e($location['notes']) ?></div><?php endif; ?>
            <div class="card-footer">
                <div class="row text-center">
                    <div class="col"><div class="h3 m-0"><?= count($projects) ?></div><div class="text-secondary small">Projects</div></div>
                    <div class="col"><div class="h3 m-0"><?= $upcoming ?></div><div class="text-secondary small">Upcoming</div></div>
                    <div class="col"><div class="h3 m-0"><?= count($children) ?></div><div class="text-secondary small">Inside</div></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <?= tabs([
                    'projects' => ['label' => 'Projects', 'url' => url_with(['tab' => 'projects']), 'icon' => 'confetti', 'badge' => count($projects)],
                    'children' => ['label' => 'Sub-locations', 'url' => url_with(['tab' => 'children']), 'icon' => 'sitemap', 'badge' => count($children)],
                    'files'    => ['label' => 'Files', 'url' => url_with(['tab' => 'files']), 'icon' => 'paperclip'],
                ], $tab) ?>
            </div>
            <?php if ($tab === 'files'): ?>
                <div class="card-body"><?= files_panel('location', $lid) ?></div>
            <?php elseif ($tab === 'children'): ?>
                <?php if (!$children): ?>
                    <div class="card-body"><?= empty_state('No sub-locations', 'Add rooms, stages or areas within this location.', 'sitemap', $canManage ? btn('Add sub-location', url('projects/locations/new', ['parent' => $lid, 'client' => $location['client_id']]), 'plus') : '') ?></div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($children as $c): ?>
                            <a href="<?= e(url('projects/locations/' . $c['id'])) ?>" class="list-group-item list-group-item-action d-flex align-items-center">
                                <span class="avatar avatar-sm me-2 bg-azure-lt"><?= icon('door') ?></span>
                                <span><?= e($c['name']) ?><?php if ($c['archived']): ?> <?= badge('Archived', '#868e96') ?><?php endif; ?></span>
                                <span class="ms-auto badge bg-blue-lt"><?= (int) $c['project_count'] ?> projects</span>
                            </a>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($canManage): ?><div class="card-footer text-end"><?= btn('Add sub-location', url('projects/locations/new', ['parent' => $lid, 'client' => $location['client_id']]), 'plus', 'btn-sm') ?></div><?php endif; ?>
                <?php endif; ?>
            <?php elseif (!$projects): ?>
                <div class="card-body"><?= empty_state('No projects yet', 'Projects at this location will be listed here.', 'confetti', can('projects.create') ? btn('New project', url('projects/shows/new'), 'plus') : '') ?></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table table-hover">
                        <thead><tr><th>Project</th><th>Client</th><th>Dates</th><th>Status</th></tr></thead>
                        <tbody>
                        <?php foreach ($projects as $p): ?>
                            <tr>
                                <td><a href="<?= e(url('projects/shows/' . $p['id'])) ?>"><?= e($p['name']) ?></a><?php if ($p['archived']): ?> <?= badge('Archived', '#868e96') ?><?php endif; ?></td>
                                <td class="text-secondary"><?= e($p['client_name'] ?: '—') ?></td>
                                <td class="text-secondary"><?= e(projects_date_range($p['start_at'], $p['end_at'])) ?></td>
                                <td><?= projects_status_badge($p['status'], $p['status_color']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
