<?php
defined('APP_ROOT') || exit;
require_perm('cms.view');
require_once __DIR__ . '/../_lib.php';

$canEdit = can('cms.edit');
$pages = DB::all(
    'SELECT c.id, c.title, c.icon, c.is_visible, c.show_on_dashboard, c.views, c.created_at, c.updated_at, LEFT(c.body, 800) AS body
       FROM cms_pages c' . ($canEdit ? '' : ' WHERE c.is_visible = 1') . '
      ORDER BY c.sort_order, c.title'
);

page([
    'title'    => 'Wiki',
    'subtitle' => count($pages) . ' ' . (count($pages) === 1 ? 'page' : 'pages'),
    'menu'     => 'wiki',
    'actions'  => $canEdit ? btn('New page', url('people/wiki/new'), 'plus') : '',
]);
?>
<div class="card">
    <div class="card-header">
        <div class="input-icon w-100" style="max-width:24rem">
            <span class="input-icon-addon"><?= icon('search') ?></span>
            <input type="search" class="form-control" placeholder="Search pages…" data-filter="[data-wiki-row]" aria-label="Search pages">
        </div>
        <?php if ($canEdit && $pages): ?><div class="card-actions text-secondary small"><?= icon('grip-vertical') ?> Drag to reorder</div><?php endif; ?>
    </div>
    <?php if (!$pages): ?>
        <div class="card-body"><?= empty_state('No wiki pages yet', 'Share how-tos, policies and handy info with the team.', 'book', $canEdit ? btn('Write the first page', url('people/wiki/new'), 'plus') : '') ?></div>
    <?php else: ?>
        <div class="list-group list-group-flush"<?= $canEdit ? ' data-sortable data-sort-url="' . e(url('sort')) . '" data-sort-table="cms_pages"' : '' ?>>
            <?php foreach ($pages as $p): ?>
                <div class="list-group-item" data-id="<?= (int) $p['id'] ?>" data-wiki-row>
                    <div class="row align-items-center">
                        <?php if ($canEdit): ?><div class="col-auto"><span class="sortable-handle cursor-move text-secondary"><?= icon('grip-vertical') ?></span></div><?php endif; ?>
                        <div class="col-auto"><?= people_icon_tile($p['icon'] ?: 'file-text', '#d6336c') ?></div>
                        <div class="col text-truncate">
                            <a href="<?= e(url('people/wiki/' . $p['id'])) ?>" class="text-reset fw-bold"><?= e($p['title']) ?></a>
                            <?php if ($p['show_on_dashboard']): ?><span class="badge bg-pink-lt ms-1"><?= icon('pin', 'me-1') ?>Dashboard</span><?php endif; ?>
                            <?php if (!$p['is_visible']): ?><span class="badge bg-secondary-lt ms-1"><?= icon('eye-off', 'me-1') ?>Unpublished</span><?php endif; ?>
                            <div class="text-secondary small text-truncate"><?= e(truncate(trim(html_entity_decode(strip_tags((string) $p['body']))), 140)) ?></div>
                        </div>
                        <div class="col-auto text-secondary small text-end d-none d-md-block">
                            <div><?= icon('eye', 'me-1') ?><?= (int) $p['views'] ?></div>
                            <div><?= e(time_ago($p['updated_at'] ?: $p['created_at'])) ?></div>
                        </div>
                        <?php if ($canEdit): ?>
                            <div class="col-auto">
                                <a href="<?= e(url('people/wiki/' . $p['id'] . '/edit')) ?>" class="btn btn-sm btn-icon" title="Edit"><?= icon('edit') ?></a>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>
