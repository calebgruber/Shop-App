<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$canManage = can('locations.manage');
page([
    'title'   => 'Locations',
    'subtitle'=> 'Venues, sites and rooms where projects take place',
    'actions' => $canManage ? btn('New location', url('projects/locations/new'), 'plus') : '',
]);

$q = trim((string) query('q', ''));
$archived = query('archived') === '1';
$where = ['l.archived = :archived'];
$params = ['archived' => $archived ? 1 : 0];
if ($q !== '') {
    $where[] = '(l.name LIKE :q1 OR l.address LIKE :q2 OR pl.name LIKE :q3)';
    $params += ['q1' => DB::like($q), 'q2' => DB::like($q), 'q3' => DB::like($q)];
}
$w = implode(' AND ', $where);
$sort = sort_sql([
    'name'     => 'l.name',
    'parent'   => 'pl.name',
    'projects' => 'project_count',
    'next'     => 'next_start',
], 'name');
$p = projects_location_page(
    DB::all("SELECT l.*, pl.name AS parent_name, CASE WHEN $w THEN 1 ELSE 0 END AS location_matches,
            (SELECT COUNT(*) FROM projects p WHERE p.location_id = l.id AND p.deleted_at IS NULL) AS project_count,
            (SELECT COUNT(*) FROM locations ch WHERE ch.parent_id = l.id) AS child_count,
            (SELECT MIN(p.start_at) FROM projects p WHERE p.location_id = l.id AND p.deleted_at IS NULL AND p.end_at >= NOW()) AS next_start
       FROM locations l
  LEFT JOIN locations pl ON pl.id = l.parent_id
       {$sort[0]}, l.name ASC, l.id ASC", $params),
    (int) query('page', 1),
    (int) query('per_page', 25)
);
?>
<div class="card">
    <div class="card-header">
        <form method="get" class="d-flex flex-wrap gap-2 w-100" data-no-loader>
            <div class="input-icon flex-fill">
                <span class="input-icon-addon"><?= icon('search') ?></span>
                <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search name or address…">
            </div>
            <select name="archived" class="form-select w-auto" data-submit-on-change="1" aria-label="Archived">
                <option value="0" <?= $archived ? '' : 'selected' ?>>Active</option>
                <option value="1" <?= $archived ? 'selected' : '' ?>>Archived</option>
            </select>
            <button class="btn" type="submit"><?= icon('filter') ?> Filter</button>
        </form>
    </div>
    <div class="card-body py-2 text-secondary small">Parents are followed by their nested locations; sorting applies within each level. Filters and page limits apply to matching locations only; full paths retain parent context.</div>
    <?php if (!$p['rows']): ?>
        <div class="card-body"><?= empty_state('No locations found', $q ? 'Try a different search.' : 'Add venues so projects can be tied to a place.', 'map-pin', $canManage ? btn('New location', url('projects/locations/new'), 'plus') : '') ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table table-hover">
                <thead><tr>
                    <?= sort_th('Name', 'name', $sort) ?>
                    <?= sort_th('Inside', 'parent', $sort) ?>
                    <?= sort_th('Next project', 'next', $sort) ?>
                    <?= sort_th('Projects', 'projects', $sort, 'text-end') ?>
                    <th class="w-1"></th>
                </tr></thead>
                <tbody>
                <?php foreach ($p['rows'] as $l): ?>
                    <tr>
                        <td>
                            <a href="<?= e(url('projects/locations/' . $l['id'])) ?>" class="d-flex align-items-center text-reset" style="margin-left: <?= min(5, max(0, $l['tree_level'] - 1)) * 1.5 ?>rem">
                                <span class="avatar avatar-sm me-2 bg-blue-lt"><?= icon($l['parent_id'] ? 'door' : 'building') ?></span>
                                <div>
                                    <div class="fw-medium"><?= e($l['name']) ?></div>
                                    <?php if ($l['parent_id']): ?><div class="small text-secondary"><?= e($l['tree_path']) ?></div><?php endif; ?>
                                    <?php if ($l['tree_warning']): ?><div class="small text-warning"><?= e($l['tree_warning']) ?></div><?php endif; ?>
                                    <?php if ($l['address']): ?><div class="small text-secondary"><?= e(truncate(str_replace(["\r", "\n"], [' ', ', '], $l['address']), 60)) ?></div><?php endif; ?>
                                </div>
                            </a>
                        </td>
                        <td><?= $l['parent_id'] ? '<a href="' . e(url('projects/locations/' . $l['parent_id'])) . '" class="text-secondary">' . e($l['parent_name'] ?? ('Missing location #' . $l['parent_id'])) . '</a>' : '<span class="text-secondary">—</span>' ?>
                            <?php if ($l['child_count']): ?><span class="badge bg-azure-lt ms-1" title="Sub-locations"><?= (int) $l['child_count'] ?> inside</span><?php endif; ?></td>
                        <td class="text-secondary"><?= $l['next_start'] ? e(fmt_date($l['next_start'])) : '—' ?></td>
                        <td class="text-end"><span class="badge bg-blue-lt"><?= (int) $l['project_count'] ?></span></td>
                        <td><?= btn('Open', url('projects/locations/' . $l['id']), '', 'btn-sm') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pagination($p) ?>
    <?php endif; ?>
</div>
