<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$project = projects_load(route_id()) ?? abort(404);
$pid = (int) $project['id'];
require_once __DIR__ . '/_order.php';
require_once __DIR__ . '/_dates.php';

if (is_post()) {
    if (in_array(input('action'), ['date_add', 'date_delete'], true)) {
        projects_dates_handle((string) input('action'), $pid);
    }
    if (in_array(input('action'), ['order_save','order_create','order_revision','order_scan'], true)) {
        require __DIR__ . '/_order_actions.php';
    }
    require __DIR__ . '/_actions.php';
}
if (query('pick_list') === '1') {
    require_perm('projects.view');
    if (!$project['uses_assets']) {
        abort(404);
    }
    require __DIR__ . '/_physical_pick_list.php';
    return;
}
if (in_array(query('order_api'),['revision','latest','version','import_options','import'],true)) {
    require_perm('projects.view');
    if (in_array(query('order_api'), ['import_options', 'import'], true)) {
        require_perm('projects.assets');
        $sourceId = id_in('source_id', 'get');
        $source = $sourceId && $sourceId !== $pid ? projects_load($sourceId) : null;
        if (!$project['uses_assets'] || !$source || !$source['uses_assets']) {
            json_response(['error'=>'Source show not found.'], 404);
        }
        if (query('order_api') === 'import_options') {
            json_response(['revisions'=>DB::all('SELECT id,revision_number,created_at FROM project_order_revisions WHERE project_id=? ORDER BY revision_number DESC', [$sourceId])]);
        }
        $revisionId = id_in('revision_id', 'get');
        if (isset($_GET['revision_id']) && $_GET['revision_id'] !== '' && !$revisionId) {
            json_response(['error'=>'Source revision not found.'], 404);
        }
        if ($revisionId) {
            $sourceRevision = DB::one('SELECT snapshot_json FROM project_order_revisions WHERE id=? AND project_id=?', [$revisionId, $sourceId]);
            if (!$sourceRevision) {
                json_response(['error'=>'Source revision not found.'], 404);
            }
            $snapshot = json_decode($sourceRevision['snapshot_json'], true);
            if (!is_array($snapshot) || !isset($snapshot['lines']) || !is_array($snapshot['lines'])) {
                json_response(['error'=>'Source revision is invalid.'], 422);
            }
        } else {
            DB::run('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $result = DB::transaction(function () use ($sourceId) {
                DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE', [$sourceId]);
                $source = projects_load($sourceId);
                if (!$source || !$source['uses_assets']) {
                    return ['error'=>'Source show not found.', 'status'=>404];
                }
                $header = DB::one('SELECT * FROM project_orders WHERE project_id=? FOR UPDATE', [$sourceId]);
                $snapshot = projects_order_snapshot($source);
                if (!$snapshot['lines'] && (int)($header['version'] ?? 0) === 0
                    && DB::value('SELECT 1 FROM project_assets WHERE project_id=? LIMIT 1', [$sourceId])) {
                    return ['error'=>'Legacy allocations cannot be copied as an order; retain the source for history and create a product order in a new show.', 'status'=>422];
                }
                return ['snapshot'=>$snapshot];
            });
            if (isset($result['error'])) {
                json_response(['error'=>$result['error']], $result['status']);
            }
            $snapshot = $result['snapshot'];
        }
        json_response(projects_order_public_snapshot($snapshot));
    }
    if (query('order_api') === 'version') {
        $header = projects_order_header($pid);
        json_response(['version'=>(int)$header['version'],'created'=>!empty($header['created_at'])]);
    }
    if (query('order_api') === 'latest') {
        $header = projects_order_header($pid);
        json_response(projects_order_public_snapshot(projects_order_comparison_snapshot(projects_order_snapshot($project), $pid)) + ['version'=>(int)$header['version']]);
    }
    $revision = DB::one('SELECT id,revision_number,snapshot_json FROM project_order_revisions WHERE id=? AND project_id=?', [id_in('revision_id', 'get'), $pid]);
    if (!$revision) {
        json_response(['error'=>'Revision not found.'], 404);
    }
    json_response(projects_order_public_snapshot(projects_order_comparison_snapshot(json_decode($revision['snapshot_json'], true), $pid, (int)$revision['revision_number'])) + ['revision_id'=>(int)$revision['id'],'revision_number'=>(int)$revision['revision_number']]);
}

// Tabs – hidden when the project type does not use the feature.
$tabs = ['overview' => ['label' => 'Overview', 'icon' => 'layout-dashboard']];
if ($project['uses_assets']) {
    $tabs['order'] = ['label' => 'Product order', 'icon' => 'table'];
    $tabs['scan'] = ['label' => 'Operations', 'icon' => 'barcode'];
}
if ($project['uses_finance'] && can('projects.finance')) {
    $tabs['finance'] = ['label' => 'Finance', 'icon' => 'coin'];
}
$tabs['notes'] = ['label' => 'Notes', 'icon' => 'notes', 'badge' => (string) (int) DB::value('SELECT COUNT(*) FROM project_notes WHERE project_id = ?', [$pid])];
if ($project['uses_files']) {
    $tabs['files'] = ['label' => 'Files', 'icon' => 'paperclip'];
}
$tabs['log'] = ['label' => 'Log', 'icon' => 'history'];
foreach ($tabs as $k => &$t) {
    $t['url'] = url('projects/shows/' . $pid, $k === 'overview' ? [] : ['tab' => $k]);
}
unset($t);
$tab = query('tab') === 'assets' && $project['uses_assets'] ? 'order' : enum_in('tab', array_keys($tabs), 'overview', 'get');
if ($tab === 'scan') {
    redirect('operations/'.projects_operation_steps($pid)[0],['show_id'=>$pid]);
}

// Header actions
$here = url('projects/shows/' . $pid);
$actions = '';
if (can('reports.view') && can('reports.export')) {
    $actions .= btn('Documents',url('reports/documents',['project_id'=>$pid]),'file-export');
}
if (can('projects.edit')) {
    $actions .= btn('Edit', url('projects/shows/' . $pid . '/edit'), 'edit', 'btn-primary');
}
$menu = [];
if ($project['uses_assets'] && can('projects.view')) {
    $menu[] = '<a class="dropdown-item" href="' . e(url('projects/shows/' . $pid, ['pick_list' => 1])) . '">' . icon('printer', 'dropdown-item-icon') . 'Physical pick list</a>';
}
if (can('projects.create')) {
    $menu[] = '<form method="post" action="' . e($here) . '" data-confirm="Duplicate this project and its order draft? Physical allocations and revisions will not be copied.">' . csrf_field()
        . '<input type="hidden" name="action" value="duplicate"><button class="dropdown-item" type="submit">' . icon('copy', 'dropdown-item-icon') . 'Duplicate</button></form>';
    $menu[] = '<a class="dropdown-item" href="' . e(url('projects/shows/new', ['parent' => $pid])) . '">' . icon('subtask', 'dropdown-item-icon') . 'New sub-project</a>';
}
if (can('projects.delete')) {
    $menu[] = '<div class="dropdown-divider"></div>';
    $menu[] = '<form method="post" action="' . e($here) . '">' . csrf_field()
        . '<input type="hidden" name="action" value="' . ($project['archived'] ? 'unarchive' : 'archive') . '"><button class="dropdown-item" type="submit">'
        . icon($project['archived'] ? 'archive-off' : 'archive', 'dropdown-item-icon') . ($project['archived'] ? 'Unarchive' : 'Archive') . '</button></form>';
    $menu[] = '<form method="post" action="' . e($here) . '" data-confirm="Delete this project? It will be hidden everywhere.">' . csrf_field()
        . '<input type="hidden" name="action" value="delete"><button class="dropdown-item text-danger" type="submit">' . icon('trash', 'dropdown-item-icon') . 'Delete</button></form>';
}
if ($menu) {
    $actions .= '<div class="dropdown"><button class="btn btn-icon" data-bs-toggle="dropdown" aria-label="More actions">' . icon('dots-vertical') . '</button>'
        . '<div class="dropdown-menu dropdown-menu-end">' . implode('', $menu) . '</div></div>';
}

$titleHtml = e($project['name']) . ' <span class="ms-2 align-middle">' . projects_status_badge($project['status_name'], $project['status_color']) . '</span>'
    . ($project['archived'] ? ' <span class="align-middle">' . badge('Archived', '#868e96') . '</span>' : '');
page([
    'title'      => $project['name'],
    'title_html' => $titleHtml,
    'pretitle'   => ($project['type_name'] ?: 'Project') . ' · #' . $pid,
    'back'       => url('projects/shows'),
    'actions'    => $actions,
    'menu'       => 'shows',
    'libs'       => [],
]);
$canEdit = can('projects.edit');
$extraDates = DB::all('SELECT id, label, start_at, end_at, notes FROM project_dates WHERE project_id = ? ORDER BY start_at, id', [$pid]);
$dateErrors = array_filter([error_for('pd_label'), error_for('pd_start'), error_for('pd_end')]);
?>
<div class="row row-cards mb-3 d-print-none">
    <div class="col-12">
        <div class="card card-sm">
            <div class="card-body">
                <div class="row g-3 align-items-center">
                    <div class="col-sm-6 col-lg-3 d-flex align-items-center">
                        <span class="avatar me-3" style="background:<?= e(module_color()) ?>22;color:<?= e(module_color()) ?>"><?= icon('calendar-event') ?></span>
                        <div>
                            <div class="fw-medium"><?= e(projects_date_range($project['start_at'], $project['end_at'], true)) ?></div>
                            <div class="text-secondary small"><?= $project['start_at'] ? e(hire_days($project['start_at'], $project['end_at']) . ' day(s) · ' . time_ago($project['start_at'])) : 'Dates to be confirmed' ?></div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-lg-3 d-flex align-items-center">
                        <span class="avatar me-3 bg-azure-lt"><?= icon('building-store') ?></span>
                        <div class="text-truncate">
                            <div class="fw-medium text-truncate"><?= e($project['contact_name'] !== null && $project['contact_name'] !== '' ? $project['contact_name'] : '—') ?></div>
                            <div class="text-secondary small"><?= e(ProductionContact::label()) ?></div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-lg-3 d-flex align-items-center">
                        <span class="avatar me-3 bg-orange-lt"><?= icon('map-pin') ?></span>
                        <div class="text-truncate">
                            <div class="fw-medium text-truncate"><?php if ($project['location_id']): ?><a href="<?= e(url('projects/locations/' . $project['location_id'])) ?>" class="text-reset"><?= e($project['location_name']) ?></a><?php else: ?>No location<?php endif; ?></div>
                            <div class="text-secondary small">Location</div>
                        </div>
                    </div>
                    <div class="col-sm-6 col-lg-3 d-flex align-items-center">
                        <?php if ($project['manager_id']): ?>
                            <span class="me-3"><?= avatar($project, 'md') ?></span>
                            <div><div class="fw-medium"><?= e(full_name($project)) ?></div><div class="text-secondary small">Project manager</div></div>
                        <?php else: ?>
                            <span class="avatar me-3"><?= icon('user-question') ?></span>
                            <div><div class="fw-medium">Unassigned</div><div class="text-secondary small">Project manager</div></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($extraDates || $canEdit): ?>
<div class="card mb-3" id="show-dates">
    <div class="card-header">
        <h3 class="card-title"><?= icon('calendar-plus', 'me-2') ?>Additional dates</h3>
        <?php if ($canEdit): ?>
            <div class="card-actions d-print-none"><button type="button" class="btn btn-sm" data-bs-toggle="collapse" data-bs-target="#show-date-form" aria-expanded="<?= $dateErrors ? 'true' : 'false' ?>" aria-controls="show-date-form"><?= icon('plus') ?> Add date</button></div>
        <?php endif; ?>
    </div>
    <?php if ($canEdit): ?>
        <div class="collapse<?= $dateErrors ? ' show' : '' ?> d-print-none" id="show-date-form">
            <div class="card-body border-bottom">
                <form method="post" action="<?= e($here) ?>" class="row g-2">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="date_add">
                    <div class="col-md-3"><?= form_input('pd_label', 'Label', '', ['required' => true, 'maxlength' => 100, 'placeholder' => 'Load-in, Rehearsal, Pickup…']) ?></div>
                    <div class="col-md-3"><?= form_datetime('pd_start', 'Start', '', ['required' => true, 'hint' => 'Leave the time empty for all day.']) ?></div>
                    <div class="col-md-3"><?= form_datetime('pd_end', 'End', '', ['hint' => 'Optional; defaults to the start day.']) ?></div>
                    <div class="col-md-3"><?= form_input('pd_notes', 'Note', '', ['maxlength' => 500]) ?></div>
                    <div class="col-12"><button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save date</button></div>
                </form>
            </div>
        </div>
    <?php endif; ?>
    <?php if (!$extraDates): ?>
        <div class="card-body text-secondary small">No additional dates. Add load-in, rehearsal or pickup dates to show them on the calendar.</div>
    <?php else: ?>
        <div class="list-group list-group-flush">
            <?php foreach ($extraDates as $d): ?>
                <div class="list-group-item">
                    <div class="row align-items-center g-2">
                        <div class="col-auto"><span class="badge bg-blue-lt"><?= e($d['label']) ?></span></div>
                        <div class="col">
                            <div class="fw-medium"><?= e(projects_date_span($d['start_at'], $d['end_at'])) ?></div>
                            <?php if ($d['notes'] !== null && $d['notes'] !== ''): ?><div class="small text-secondary"><?= e($d['notes']) ?></div><?php endif; ?>
                        </div>
                        <?php if ($canEdit): ?>
                            <div class="col-auto d-print-none"><?= post_button($here, 'Remove', 'trash', 'btn-sm btn-ghost-danger', ['action' => 'date_delete', 'date_id' => (string) $d['id']], 'Remove this date?') ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-header d-print-none"><?= tabs($tabs, $tab) ?></div>
    <?php require __DIR__ . '/_tab_' . $tab . '.php'; ?>
</div>
<?= projects_modal_fill_script() ?>
