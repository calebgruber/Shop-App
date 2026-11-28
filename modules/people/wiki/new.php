<?php
defined('APP_ROOT') || exit;
require_perm('cms.view');
require_perm('cms.edit');
require __DIR__ . '/_save.php';

page(['title' => 'New wiki page', 'back' => url('people/wiki'), 'menu' => 'wiki', 'libs' => ['hugerte']]);

if (is_post()) {
    [$data, $errors] = people_wiki_form_data();
    if ($errors) {
        fail_back($errors);
    }
    $data['created_by'] = auth_id();
    $data['sort_order'] = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM cms_pages');
    $id = DB::insert('cms_pages', $data);
    audit('cms.create', 'cms', $id, ['title' => $data['title']]);
    flash('success', 'Page created.');
    redirect('people/wiki/' . $id);
}

$wiki = [];
require __DIR__ . '/_form.php';
