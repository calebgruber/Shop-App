<?php
defined('APP_ROOT') || exit;
require_perm('cms.view');
require_perm('cms.edit');
require __DIR__ . '/_save.php';

$wiki = people_wiki_page(route_id());
$wikiId = (int) $wiki['id'];

if (is_post()) {
    if (input('action') === 'delete') {
        DB::delete('cms_pages', ['id' => $wikiId]);
        audit('cms.delete', 'cms', $wikiId, ['title' => $wiki['title']]);
        flash('success', 'Page deleted.');
        redirect('people/wiki');
    }
    [$data, $errors] = people_wiki_form_data();
    if ($errors) {
        fail_back($errors);
    }
    DB::update('cms_pages', $data, ['id' => $wikiId]);
    $changes = [];
    foreach ($data as $k => $v) {
        if ((string) ($wiki[$k] ?? '') !== (string) ($v ?? '')) {
            $changes[$k] = $k === 'body' ? '(changed)' : $v;
        }
    }
    audit('cms.update', 'cms', $wikiId, $changes);
    flash('success', 'Page saved.');
    redirect('people/wiki/' . $wikiId);
}

page([
    'title'    => 'Edit page',
    'pretitle' => $wiki['title'],
    'back'     => url('people/wiki/' . $wikiId),
    'menu'     => 'wiki',
    'libs'     => ['hugerte'],
    'actions'  => post_button(url('people/wiki/' . $wikiId . '/edit'), 'Delete', 'trash', 'btn-outline-danger', ['action' => 'delete'], 'Delete this wiki page?'),
]);
require __DIR__ . '/_form.php';
