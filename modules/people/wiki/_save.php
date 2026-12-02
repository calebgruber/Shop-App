<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

/** Wiki page or 404 (hidden pages only for editors). */
function people_wiki_page(int $id): array
{
    $p = DB::one(
        'SELECT c.*, u.first_name, u.last_name FROM cms_pages c LEFT JOIN users u ON u.id = c.created_by WHERE c.id = ?',
        [$id]
    );
    if (!$p || (!$p['is_visible'] && !can('cms.edit'))) {
        abort(404);
    }
    return $p;
}

/** Validate the wiki form: [data, errors]. The body is sanitised before it is stored. */
function people_wiki_form_data(): array
{
    $data = [
        'title'             => str_in('title', 190),
        'icon'              => icon_in('icon', 'file-text'),
        'body'              => clean_html(text_in('body', 4000000)) ?: null,
        'is_visible'        => bool_in('is_visible'),
        'show_on_dashboard' => bool_in('show_on_dashboard'),
    ];
    $errors = [];
    if ($data['title'] === '') {
        $errors['title'] = 'Please enter a title.';
    }
    return [$data, $errors];
}
