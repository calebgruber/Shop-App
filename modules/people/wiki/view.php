<?php
defined('APP_ROOT') || exit;
require_perm('cms.view');
require __DIR__ . '/_save.php';

$wiki = people_wiki_page(route_id());
$wikiId = (int) $wiki['id'];
DB::run('UPDATE cms_pages SET views = views + 1, updated_at = updated_at WHERE id = ?', [$wikiId]);
$wiki['views']++;

$canEdit = can('cms.edit');
$others = DB::all('SELECT id, title, icon FROM cms_pages WHERE id <> ?' . ($canEdit ? '' : ' AND is_visible = 1') . ' ORDER BY sort_order, title LIMIT 30', [$wikiId]);

page([
    'title'      => $wiki['title'],
    'title_html' => icon($wiki['icon'] ?: 'file-text', 'me-2 text-pink') . e($wiki['title'])
        . (!$wiki['is_visible'] ? ' <span class="badge bg-secondary-lt ms-2">' . icon('eye-off', 'me-1') . 'Unpublished</span>' : ''),
    'pretitle'   => 'Wiki',
    'back'       => url('people/wiki'),
    'menu'       => 'wiki',
    'actions'    => $canEdit ? btn('Edit', url('people/wiki/' . $wikiId . '/edit'), 'edit', 'btn-outline-primary') : '',
]);
?>
<div class="row row-cards">
    <div class="col-lg-9">
        <div class="card">
            <div class="card-body">
                <div class="markdown">
                    <?= $wiki['body'] ? clean_html($wiki['body']) : empty_state('This page is empty', $canEdit ? 'Edit the page to add some content.' : '', 'file-text') ?>
                </div>
            </div>
            <div class="card-footer text-secondary small d-flex flex-wrap gap-3">
                <span><?= icon('eye', 'me-1') ?><?= (int) $wiki['views'] ?> views</span>
                <?php if ($wiki['first_name']): ?><span><?= icon('user', 'me-1') ?>Created by <?= e(full_name($wiki)) ?></span><?php endif; ?>
                <span><?= icon('clock', 'me-1') ?>Updated <?= e(time_ago($wiki['updated_at'] ?: $wiki['created_at'])) ?></span>
                <?php if ($wiki['show_on_dashboard']): ?><span class="badge bg-pink-lt"><?= icon('pin', 'me-1') ?>On dashboard</span><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-3">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('book', 'me-2') ?>Other pages</h3></div>
            <?php if (!$others): ?>
                <div class="card-body text-secondary">No other pages.</div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($others as $o): ?>
                        <a href="<?= e(url('people/wiki/' . $o['id'])) ?>" class="list-group-item list-group-item-action"><?= icon($o['icon'] ?: 'file-text', 'me-2 text-secondary') ?><?= e($o['title']) ?></a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
