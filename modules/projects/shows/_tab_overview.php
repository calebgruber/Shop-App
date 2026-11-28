<?php
/** @var array $project @var int $pid @var bool $canEdit */
defined('APP_ROOT') || exit;

$children = DB::all(
    'SELECT p.id, p.name, p.start_at, p.end_at, s.name AS status_name, s.color AS status_color
       FROM projects p LEFT JOIN project_statuses s ON s.id = p.status_id
      WHERE p.parent_id = ? AND p.deleted_at IS NULL ORDER BY p.start_at',
    [$pid]
);
$notes = DB::all(
    'SELECT n.*, u.first_name, u.last_name, u.color FROM project_notes n LEFT JOIN users u ON u.id = n.user_id
      WHERE n.project_id = ? ORDER BY n.id DESC LIMIT 3',
    [$pid]
);
$crew = $project['uses_crew'] ? DB::all(
    'SELECT pc.*, u.first_name, u.last_name, u.color FROM project_crew pc LEFT JOIN users u ON u.id = pc.user_id
      WHERE pc.project_id = ? ORDER BY pc.sort_order, pc.id',
    [$pid]
) : [];
$assetSummary = $project['uses_assets'] ? DB::all(
    'SELECT COALESCE(s.name, \'No status\') AS name, COALESCE(s.color, \'#868e96\') AS color, COUNT(*) AS n
       FROM project_assets pa LEFT JOIN assignment_statuses s ON s.id = pa.assignment_status_id
      WHERE pa.project_id = ? GROUP BY s.id, s.name, s.color, s.sort_order ORDER BY s.sort_order',
    [$pid]
) : [];
$assetTotal = array_sum(array_column($assetSummary, 'n'));
$showFinance = $project['uses_finance'] && can('projects.finance');
$fin = $showFinance ? project_finance($project) : null;
?>
<div class="card-body">
    <?php if ($fin): ?>
        <div class="row row-cards mb-3">
            <div class="col-sm-6 col-xl-3"><?= stat_card('Total charges', money($fin['total']), 'receipt', '#066fd1', url('projects/shows/' . $pid, ['tab' => 'finance']), 'Hire ' . money($fin['hire'])) ?></div>
            <div class="col-sm-6 col-xl-3"><?= stat_card('Received', money($fin['received']), 'cash', '#2fb344', url('projects/shows/' . $pid, ['tab' => 'finance'])) ?></div>
            <div class="col-sm-6 col-xl-3"><?= stat_card('Outstanding', money($fin['outstanding']), 'alert-circle', $fin['outstanding'] > 0 ? '#d63939' : '#2fb344', url('projects/shows/' . $pid, ['tab' => 'finance'])) ?></div>
            <div class="col-sm-6 col-xl-3"><?= stat_card('Sub-hire & staff', money($fin['subhire'] + $fin['staff']), 'truck', '#f76707', url('projects/shows/' . $pid, ['tab' => 'finance'])) ?></div>
        </div>
    <?php endif; ?>

    <div class="row row-cards">
        <div class="col-lg-7">
            <h3 class="mb-3"><?= icon('info-circle', 'me-1') ?>Details</h3>
            <div class="datagrid mb-4">
                <div class="datagrid-item"><div class="datagrid-title">Type</div><div class="datagrid-content"><?= $project['type_name'] ? badge($project['type_name'], $project['type_color']) : '—' ?></div></div>
                <div class="datagrid-item"><div class="datagrid-title">Status</div><div class="datagrid-content"><?= projects_status_badge($project['status_name'], $project['status_color']) ?></div></div>
                <div class="datagrid-item"><div class="datagrid-title">Client</div><div class="datagrid-content"><?= $project['client_id'] ? '<a href="' . e(url('projects/clients/' . $project['client_id'])) . '">' . e($project['client_name']) . '</a>' : '—' ?></div></div>
                <div class="datagrid-item"><div class="datagrid-title">Location</div><div class="datagrid-content"><?= $project['location_id'] ? '<a href="' . e(url('projects/locations/' . $project['location_id'])) . '">' . e($project['location_name']) . '</a>' : '—' ?></div></div>
                <div class="datagrid-item"><div class="datagrid-title">Starts</div><div class="datagrid-content"><?= e(fmt_date($project['start_at'], true)) ?></div></div>
                <div class="datagrid-item"><div class="datagrid-title">Ends</div><div class="datagrid-content"><?= e(fmt_date($project['end_at'], true)) ?></div></div>
                <div class="datagrid-item"><div class="datagrid-title">Deliver / collect</div><div class="datagrid-content"><?= e(fmt_date($project['deliver_at'], true)) ?></div></div>
                <div class="datagrid-item"><div class="datagrid-title">Kit returned</div><div class="datagrid-content"><?= e(fmt_date($project['return_at'], true)) ?></div></div>
                <div class="datagrid-item"><div class="datagrid-title">Manager</div><div class="datagrid-content">
                    <?php if ($project['manager_id']): ?><div class="d-flex align-items-center"><?= avatar($project, 'xs') ?><span class="ms-2"><?= e(full_name($project)) ?></span></div><?php else: ?>—<?php endif; ?>
                </div></div>
                <div class="datagrid-item"><div class="datagrid-title">Parent project</div><div class="datagrid-content"><?= $project['parent_id'] ? '<a href="' . e(url('projects/shows/' . $project['parent_id'])) . '">' . e($project['parent_name']) . '</a>' : '—' ?></div></div>
                <div class="datagrid-item"><div class="datagrid-title">Created</div><div class="datagrid-content"><?= e(fmt_date($project['created_at'], true)) ?><?= $project['cb_first'] ? ' by ' . e(trim($project['cb_first'] . ' ' . $project['cb_last'])) : '' ?></div></div>
                <div class="datagrid-item"><div class="datagrid-title">Last updated</div><div class="datagrid-content"><?= e($project['updated_at'] ? time_ago($project['updated_at']) : '—') ?></div></div>
            </div>

            <?php if ($project['description']): ?>
                <h4 class="subheader">Description</h4>
                <div class="mb-4"><?= nl2br_e($project['description']) ?></div>
            <?php endif; ?>
            <?php if ($project['invoice_notes'] || $project['delivery_notes']): ?>
                <div class="row mb-4">
                    <?php if ($project['invoice_notes']): ?><div class="col-md-6"><h4 class="subheader">Invoice notes</h4><div class="text-secondary"><?= nl2br_e($project['invoice_notes']) ?></div></div><?php endif; ?>
                    <?php if ($project['delivery_notes']): ?><div class="col-md-6"><h4 class="subheader">Delivery notes</h4><div class="text-secondary"><?= nl2br_e($project['delivery_notes']) ?></div></div><?php endif; ?>
                </div>
            <?php endif; ?>

            <?php if ($children): ?>
                <h4 class="subheader">Sub-projects</h4>
                <div class="list-group mb-4">
                    <?php foreach ($children as $c): ?>
                        <a href="<?= e(url('projects/shows/' . $c['id'])) ?>" class="list-group-item list-group-item-action d-flex align-items-center">
                            <span class="me-2"><?= status_dot($c['status_color']) ?></span><?= e($c['name']) ?>
                            <span class="ms-auto small text-secondary"><?= e(projects_date_range($c['start_at'], $c['end_at'])) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="col-lg-5">
            <?php if ($canEdit): ?>
                <div class="card mb-3">
                    <div class="card-status-top" style="background:<?= e(hex_color($project['status_color'], '#868e96')) ?>"></div>
                    <div class="card-header"><h3 class="card-title"><?= icon('flag', 'me-2') ?>Change status</h3></div>
                    <form method="post" action="<?= e(url('projects/shows/' . $pid)) ?>" class="card-body">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="status">
                        <?= form_selectgroup('status_id', '', projects_status_options(), $project['status_id']) ?>
                        <button type="submit" class="btn btn-primary w-100"><?= icon('check') ?> Update status</button>
                    </form>
                </div>
            <?php endif; ?>

            <?php if ($project['uses_assets']): ?>
                <div class="card mb-3">
                    <div class="card-header"><h3 class="card-title"><?= icon('packages', 'me-2') ?>Kit progress</h3>
                        <div class="card-actions"><a href="<?= e(url('projects/shows/' . $pid, ['tab' => 'assets'])) ?>" class="btn btn-sm">Open</a></div></div>
                    <div class="card-body">
                        <?php if (!$assetTotal): ?>
                            <div class="text-secondary">No assets assigned yet.</div>
                        <?php else: ?>
                            <div class="progress progress-separated mb-3">
                                <?php foreach ($assetSummary as $s): ?>
                                    <div class="progress-bar" role="progressbar" style="width: <?= round($s['n'] / $assetTotal * 100, 1) ?>%; background-color: <?= e(hex_color($s['color'])) ?>" title="<?= e($s['name']) ?>"></div>
                                <?php endforeach; ?>
                            </div>
                            <div class="row g-2">
                                <?php foreach ($assetSummary as $s): ?>
                                    <div class="col-auto d-flex align-items-center pe-2"><?= status_dot($s['color']) ?><span class="ms-1"><?= e($s['name']) ?></span><span class="ms-2 text-secondary"><?= (int) $s['n'] ?></span></div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($project['uses_crew']): ?>
                <div class="card mb-3">
                    <div class="card-header"><h3 class="card-title"><?= icon('users', 'me-2') ?>Crew</h3>
                        <div class="card-actions"><a href="<?= e(url('projects/shows/' . $pid, ['tab' => 'crew'])) ?>" class="btn btn-sm">Manage</a></div></div>
                    <div class="card-body">
                        <?php if (!$crew): ?>
                            <div class="text-secondary">Nobody assigned yet.</div>
                        <?php else: ?>
                            <div class="avatar-list avatar-list-stacked mb-2">
                                <?php foreach (array_slice($crew, 0, 12) as $c): ?>
                                    <?= $c['user_id'] ? avatar($c) : avatar(['first_name' => $c['external_name'], 'color' => '#868e96']) ?>
                                <?php endforeach; ?>
                                <?php if (count($crew) > 12): ?><span class="avatar avatar-sm rounded">+<?= count($crew) - 12 ?></span><?php endif; ?>
                            </div>
                            <div class="small text-secondary"><?= e(implode(' · ', array_unique(array_column($crew, 'role_name')))) ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="card">
                <div class="card-header"><h3 class="card-title"><?= icon('notes', 'me-2') ?>Latest notes</h3>
                    <div class="card-actions"><a href="<?= e(url('projects/shows/' . $pid, ['tab' => 'notes'])) ?>" class="btn btn-sm">All notes</a></div></div>
                <?php if (!$notes): ?>
                    <div class="card-body text-secondary">No notes yet.</div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($notes as $n): ?>
                            <div class="list-group-item">
                                <div class="d-flex align-items-start">
                                    <?= avatar($n, 'sm') ?>
                                    <div class="ms-2 flex-fill">
                                        <div class="fw-medium"><?= e($n['title']) ?></div>
                                        <?php if ($n['body']): ?><div class="text-secondary small"><?= e(truncate($n['body'], 140)) ?></div><?php endif; ?>
                                        <div class="small text-secondary mt-1"><?= e(full_name($n) ?: 'Unknown') ?> · <?= e(time_ago($n['created_at'])) ?></div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
