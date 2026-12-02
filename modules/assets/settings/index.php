<?php
defined('APP_ROOT') || exit;
require_perm('assets.settings');
require_once __DIR__ . '/../_lib.php';

$tab = enum_in('tab', ['categories', 'manufacturers', 'statuses', 'tagging'], 'categories', 'get');
$back = fn (string $t) => redirect('assets/settings', ['tab' => $t]);

if (is_post() && query('action') === 'category_order') {
    page(['layout' => false]);
    $raw = json_decode((string) file_get_contents('php://input'), true);
    $posted = is_array($raw) && is_array($raw['items'] ?? null) ? $raw['items'] : [];
    if (count($posted) > 1000) {
        json_response(['error' => 'Too many categories'], 422);
    }
    $ok = DB::transaction(function () use ($posted) {
        assets_lock_identifiers();
        $existing = DB::all('SELECT id, parent_id FROM asset_categories ORDER BY id FOR UPDATE');
        $parents = [];
        foreach ($posted as $item) {
            if (!is_array($item) || !is_int($item['id'] ?? null) || $item['id'] <= 0
                || !(($item['parent_id'] ?? null) === null || (is_int($item['parent_id']) && $item['parent_id'] > 0))
                || array_key_exists($item['id'], $parents)) {
                return false;
            }
            $parents[$item['id']] = $item['parent_id'] ?? null;
        }
        $expected = array_map('intval', array_column($existing, 'id'));
        $actual = array_keys($parents);
        sort($expected);
        sort($actual);
        if ($expected !== $actual || !assets_valid_hierarchy($parents)) {
            return false;
        }
        foreach ($posted as $order => $item) {
            DB::update('asset_categories', ['parent_id' => $parents[$item['id']], 'sort_order' => $order], ['id' => $item['id']]);
        }
        audit('asset_category.reorder', 'asset_category', null, ['items' => $posted]);
        return true;
    });
    json_response($ok ? ['ok' => true] : ['error' => 'Invalid hierarchy or stale category list. Reload and try again.'], $ok ? 200 : 422);
}

if (is_post()) {
    $action = (string) input('action');
    $id = id_in('id');
    switch ($action) {
        case 'category_save':
            $data = [
                'name'  => str_in('name', 120),
                'icon'  => preg_replace('/[^a-z0-9-]/', '', strtolower(str_in('icon', 60))) ?: 'box',
                'color' => color_in('color', '#2fb344'),
                'short_name' => str_in('short_name', 30) ?: assets_abbreviation(str_in('name', 120)),
                'parent_id' => id_in('parent_id'),
            ];
            if ($data['name'] === '') {
                flash('danger', 'A category needs a name.');
                $back('categories');
            }
            try {
            $data['tag'] = assets_tag_input(input('tag', ''), $data['name'], 'CAT' . (int) $id);
            DB::transaction(function () use ($id, $data) {
                assets_lock_identifiers();
                $rows = DB::all('SELECT id, parent_id FROM asset_categories ORDER BY id FOR UPDATE');
                $parents = array_column($rows, 'parent_id', 'id');
                if ($data['parent_id'] && !array_key_exists($data['parent_id'], $parents)) {
                    throw new DomainException('Choose a valid parent category.');
                }
                $parents[$id ?: -1] = $data['parent_id'];
                if (!assets_valid_hierarchy($parents)) {
                    throw new DomainException('A category cannot be its own ancestor.');
                }
                if ($id) {
                    $row = DB::one('SELECT * FROM asset_categories WHERE id = ?', [$id]) ?? abort(404);
                    DB::update('asset_categories', $data, ['id' => $id]);
                    audit('asset_category.update', 'asset_category', $id, ['changed' => assets_changed($data, $row)]);
                } else {
                    $data['sort_order'] = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM asset_categories');
                    $newId = DB::insert('asset_categories', $data);
                    audit('asset_category.create', 'asset_category', $newId, ['name' => $data['name']]);
                }
            });
            } catch (DomainException $ex) {
                flash('danger', $ex->getMessage());
                $back('categories');
            }
            flash('success', 'Category saved.');
            $back('categories');
        case 'category_bulk_style':
            try {
                $n = assets_category_bulk_style(ids_in('ids'), str_in('bulk_color', 32), str_in('bulk_icon', 80));
                flash('success', $n ? 'Updated ' . $n . ' categor' . ($n === 1 ? 'y' : 'ies') . '.' : 'Selected categories already use that style.');
            } catch (InvalidArgumentException $ex) {
                flash('danger', $ex->getMessage());
            }
            $back('categories');
        case 'category_delete':
            [$level, $message] = DB::transaction(function () use ($id) {
                assets_lock_identifiers();
                $n = (int) DB::value('SELECT COUNT(*) FROM asset_types WHERE category_id = ?', [(int) $id]);
                if (DB::value('SELECT 1 FROM asset_categories WHERE parent_id = ? LIMIT 1', [(int) $id])) {
                    return ['danger', 'Move or delete child categories first.'];
                }
                if ($n) {
                    return ['danger', 'This category is used by ' . $n . ' product' . ($n === 1 ? '' : 's') . ' and cannot be deleted.'];
                }
                if ($row = DB::one('SELECT * FROM asset_categories WHERE id = ?', [(int) $id])) {
                    DB::delete('asset_categories', ['id' => $id]);
                    audit('asset_category.delete', 'asset_category', $id, ['name' => $row['name']]);
                    return ['success', 'Category deleted.'];
                }
                return ['warning', 'Category not found.'];
            });
            flash($level, $message);
            $back('categories');
        case 'manufacturer_save':
            $data = [
                'name'    => str_in('name', 190),
                'website' => url_in('website') ?: null,
                'notes'   => text_in('notes', 5000) ?: null,
            ];
            if ($data['name'] === '') {
                flash('danger', 'A manufacturer needs a name.');
                $back('manufacturers');
            }
            if (str_in('website') !== '' && !$data['website']) {
                flash('danger', 'That website is not a valid URL.');
                $back('manufacturers');
            }
            if (DB::value('SELECT 1 FROM manufacturers WHERE name = ? AND id <> ?', [$data['name'], (int) $id])) {
                flash('danger', 'A manufacturer called "' . $data['name'] . '" already exists.');
                $back('manufacturers');
            }
            if ($id) {
                $row = DB::one('SELECT * FROM manufacturers WHERE id = ?', [$id]) ?? abort(404);
                DB::update('manufacturers', $data, ['id' => $id]);
                audit('manufacturer.update', 'manufacturer', $id, ['changed' => assets_changed($data, $row)]);
            } else {
                $id = DB::insert('manufacturers', $data);
                audit('manufacturer.create', 'manufacturer', $id, ['name' => $data['name']]);
            }
            flash('success', 'Manufacturer saved.');
            $back('manufacturers');
        case 'manufacturer_delete':
            $n = (int) DB::value('SELECT COUNT(*) FROM asset_types WHERE manufacturer_id = ?', [(int) $id]);
            if ($n) {
                flash('danger', 'This manufacturer is used by ' . $n . ' product' . ($n === 1 ? '' : 's') . ' and cannot be deleted.');
            } elseif ($row = DB::one('SELECT * FROM manufacturers WHERE id = ?', [(int) $id])) {
                DB::delete('manufacturers', ['id' => $id]);
                audit('manufacturer.delete', 'manufacturer', $id, ['name' => $row['name']]);
                flash('success', 'Manufacturer deleted.');
            }
            $back('manufacturers');
        case 'status_save':
            $data = ['name' => str_in('name', 120), 'color' => color_in('color', '#2fb344')];
            if ($data['name'] === '') {
                flash('danger', 'A status needs a name.');
                $back('statuses');
            }
            if ($id) {
                $row = DB::one('SELECT * FROM assignment_statuses WHERE id = ?', [$id]) ?? abort(404);
                DB::update('assignment_statuses', $data, ['id' => $id]);
                audit('assignment_status.update', 'assignment_status', $id, ['changed' => assets_changed($data, $row)]);
            } else {
                $data['sort_order'] = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM assignment_statuses');
                $id = DB::insert('assignment_statuses', $data);
                audit('assignment_status.create', 'assignment_status', $id, ['name' => $data['name']]);
            }
            flash('success', 'Assignment status saved.');
            $back('statuses');
        case 'status_delete':
            $n = (int) DB::value('SELECT COUNT(*) FROM project_assets WHERE assignment_status_id = ?', [(int) $id]);
            if ($n) {
                flash('danger', 'This status is used on ' . $n . ' project assignment' . ($n === 1 ? '' : 's') . ' and cannot be deleted.');
            } elseif ($row = DB::one('SELECT * FROM assignment_statuses WHERE id = ?', [(int) $id])) {
                DB::delete('assignment_statuses', ['id' => $id]);
                audit('assignment_status.delete', 'assignment_status', $id, ['name' => $row['name']]);
                flash('success', 'Assignment status deleted.');
            }
            $back('statuses');
        case 'tagging':
            $prefix = str_in('tag_prefix', 20);
            $pad = int_in('tag_padding');
            $errors = [];
            if ($prefix === '' || !preg_match('#^[A-Za-z0-9_./-]{1,20}$#', $prefix)) {
                $errors['tag_prefix'] = 'Use 1–20 letters, digits or - _ / . characters.';
            }
            if ($pad === null || $pad < 1 || $pad > 10) {
                $errors['tag_padding'] = 'Choose between 1 and 10 digits.';
            }
            if ($errors) {
                fail_back($errors, 'assets/settings?tab=tagging');
            }
            setting_set('assets.tag_prefix', $prefix);
            setting_set('assets.tag_padding', (string) $pad);
            audit('setting.update', 'setting', null, ['assets.tag_prefix' => $prefix, 'assets.tag_padding' => $pad]);
            flash('success', 'Tagging settings saved. Next tag: ' . next_asset_tag());
            $back('tagging');
    }
    $back($tab);
}

$newLabel = ['categories' => 'New category', 'manufacturers' => 'New manufacturer', 'statuses' => 'New status'];
page([
    'title'   => 'Asset settings',
    'actions' => isset($newLabel[$tab]) ? '<a href="#" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#' . $tab . '-modal-new">' . icon('plus') . ' ' . $newLabel[$tab] . '</a>' : '',
]);

$self = url('assets/settings', ['tab' => $tab]);
$modals = '';
?>
<div class="card">
    <div class="card-header">
        <?= tabs([
            'categories'    => ['label' => 'Categories', 'url' => url('assets/settings', ['tab' => 'categories']), 'icon' => 'category'],
            'manufacturers' => ['label' => 'Manufacturers', 'url' => url('assets/settings', ['tab' => 'manufacturers']), 'icon' => 'building-factory'],
            'statuses'      => ['label' => 'Assignment statuses', 'url' => url('assets/settings', ['tab' => 'statuses']), 'icon' => 'list-check'],
            'tagging'       => ['label' => 'Tagging', 'url' => url('assets/settings', ['tab' => 'tagging']), 'icon' => 'tag'],
        ], $tab) ?>
    </div>

<?php if ($tab === 'categories'):
    $rows = assets_category_rows();
    $categoryOptions = array_column($rows, 'path', 'id');
    $counts = DB::pairs('SELECT category_id, COUNT(*) FROM asset_types GROUP BY category_id');
    $form = fn (?array $r) => assets_modal(
        'categories-modal-' . ($r['id'] ?? 'new'),
        $r ? 'Edit category' : 'New category',
        $self,
        assets_modal_input('name', 'Name', $r['name'] ?? '', 'c' . ($r['id'] ?? 'new'), ['required' => true, 'maxlength' => 120])
            . assets_modal_input('short_name', 'Short name (blank = automatic abbreviation)', $r['short_name'] ?? '', 'c' . ($r['id'] ?? 'new'), ['maxlength' => 30])
            . assets_modal_input('tag', 'Category tag (ASCII letters/digits; blank = automatic)', $r['tag'] ?? '', 'c' . ($r['id'] ?? 'new'), ['maxlength' => 30, 'pattern' => '[A-Za-z0-9]{1,30}'])
            . '<div class="mb-3"><label class="form-label">Parent category</label><select name="parent_id" class="form-select"><option value="">— Top level —</option>'
            . implode('', array_map(fn ($id, $name) => '<option value="' . (int) $id . '"' . ((int) ($r['parent_id'] ?? 0) === (int) $id ? ' selected' : '') . '>' . e($name) . '</option>', array_keys($categoryOptions), $categoryOptions))
            . '</select></div>'
            . '<div class="row"><div class="col-md-7">' . assets_modal_icon('icon', 'Icon', $r['icon'] ?? 'box', 'c' . ($r['id'] ?? 'new')) . '</div>'
            . '<div class="col-md-5">' . assets_modal_color('color', 'Colour', $r['color'] ?? '#2fb344', 'c' . ($r['id'] ?? 'new')) . '</div></div>',
        ['action' => 'category_save', 'id' => $r['id'] ?? '']
    );
    $modals .= $form(null);
    ?>
    <div class="card-body border-bottom py-2 text-secondary small"><?= icon('arrows-sort', 'me-1') ?>Drag handles to reorder or move into a category's child area. Use Edit to change the parent without dragging. Cycles are rejected.</div>
    <?php if (!$rows): ?>
        <div class="card-body"><?= empty_state('No categories', 'Categories group products, e.g. Lighting / Moving Heads.', 'category') ?></div>
    <?php else: ?>
        <?php foreach ($rows as $r): $modals .= $form($r); endforeach;
        $render = function (?int $parent) use (&$render, $rows, $counts, $self) {
            echo '<div data-category-list data-parent="' . (int) $parent . '" class="ms-3 border-start ps-2 py-2" style="min-height:32px">';
            foreach ($rows as $r) {
                if (($r['parent_id'] === null ? null : (int) $r['parent_id']) !== $parent) { continue; }
                echo '<div data-category-id="' . (int) $r['id'] . '"><div class="d-flex align-items-center gap-2 p-2 border rounded bg-body">'
                    . '<input type="checkbox" class="form-check-input m-0" name="ids[]" value="' . (int) $r['id'] . '" form="category-bulk" data-category-select aria-label="Select ' . e($r['name']) . '">'
                    . '<span class="category-handle cursor-move">' . icon('grip-vertical') . '</span>'
                    . assets_cat_avatar($r['icon'], $r['color']) . '<strong>' . e($r['name']) . '</strong><span class="text-secondary">' . e($r['short_name'] ?: assets_abbreviation($r['name'])) . '</span>'
                    . '<span class="badge bg-secondary-lt">Tag: ' . e(assets_code_tag($r['tag'], $r['name'], 'CAT' . (int) $r['id'])) . '</span>'
                    . '<a class="badge bg-green-lt ms-auto" href="' . e(url('assets/types', ['category' => $r['id']])) . '">' . (int) ($counts[$r['id']] ?? 0) . ' products</a>'
                    . '<a class="btn btn-sm" data-bs-toggle="modal" href="#categories-modal-' . (int) $r['id'] . '">' . icon('edit') . ' Edit</a>'
                    . post_button($self, '', 'trash', 'btn-sm btn-ghost-danger', ['action' => 'category_delete', 'id' => $r['id']], 'Delete category?') . '</div>';
                $render((int) $r['id']);
                echo '</div>';
            }
            echo '</div>';
        };
        ?>
        <form method="post" action="<?= e($self) ?>" id="category-bulk" class="card-body border-bottom py-2 d-flex flex-wrap align-items-end gap-2">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="category_bulk_style">
            <label class="form-check mb-2 me-2"><input type="checkbox" class="form-check-input" id="category-select-all"><span class="form-check-label">Select all</span></label>
            <span class="text-secondary small mb-2 me-auto" id="category-selected-count" aria-live="polite">0 selected</span>
            <div><label class="form-label small mb-1" for="category-bulk-color">Colour</label>
                <div class="input-group input-group-sm"><span class="input-group-text p-1"><span class="avatar avatar-xs rounded" data-color-preview></span></span>
                <input type="text" name="bulk_color" id="category-bulk-color" class="form-control" data-coloris pattern="#[0-9a-fA-F]{6}" maxlength="7" placeholder="Keep current" size="10"></div></div>
            <div><label class="form-label small mb-1" for="category-bulk-icon">Icon</label>
                <div class="input-group input-group-sm"><span class="input-group-text" data-icon-preview><?= icon('point') ?></span>
                <input type="text" name="bulk_icon" id="category-bulk-icon" class="form-control" data-icon-input pattern="[a-z0-9\-]+" maxlength="60" placeholder="Keep current" size="12"></div></div>
            <button type="submit" class="btn btn-sm btn-primary" id="category-bulk-apply" disabled><?= icon('palette') ?> Apply to selected</button>
        </form>
        <?php
        echo '<div id="category-tree" class="card-body">';
        $render(null);
        echo '</div>'; ?>
        <script nonce="<?= e(csp_nonce()) ?>">
        document.addEventListener('DOMContentLoaded', function () {
            var root = document.getElementById('category-tree');
            var bulk = document.getElementById('category-bulk');
            var all = document.getElementById('category-select-all');
            var count = document.getElementById('category-selected-count');
            var apply = document.getElementById('category-bulk-apply');
            var boxes = function () { return Array.from(root.querySelectorAll('[data-category-select]')); };
            var sync = function () {
                var list = boxes();
                var n = list.filter(function (box) { return box.checked; }).length;
                all.checked = n > 0 && n === list.length;
                all.indeterminate = n > 0 && n < list.length;
                count.textContent = n + ' selected';
                apply.disabled = n === 0 || (bulk.elements.bulk_color.value.trim() === '' && bulk.elements.bulk_icon.value.trim() === '');
            };
            all.addEventListener('change', function () { boxes().forEach(function (box) { box.checked = all.checked; }); sync(); });
            root.addEventListener('change', function (event) { if (event.target.matches('[data-category-select]')) { sync(); } });
            var fieldSync = function (event) { if (event.target.type === 'text') { sync(); } };
            bulk.addEventListener('input', fieldSync);
            bulk.addEventListener('change', fieldSync);
            sync();
            root.querySelectorAll('[data-category-list]').forEach(function (list) {
                Sortable.create(list, {
                    group: 'inventory-categories', handle: '.category-handle', draggable: '[data-category-id]', animation: 150,
                    onMove: function (event) { return !event.dragged.contains(event.to); },
                    onEnd: function () {
                        var items = Array.from(root.querySelectorAll('[data-category-id]')).map(function (item) {
                            return {id: Number(item.dataset.categoryId), parent_id: Number(item.parentElement.dataset.parent) || null};
                        });
                        fetch(<?= json_encode(url('assets/settings', ['action' => 'category_order'])) ?>, {
                            method: 'POST', credentials: 'same-origin',
                            headers: {'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('meta[name="csrf-token"]').content},
                            body: JSON.stringify({items: items})
                        }).then(function (response) { if (!response.ok) { throw new Error(); } })
                        .catch(function () { alert('Could not save hierarchy. Reloading the saved categories.'); location.reload(); });
                    }
                });
            });
        });
        </script>
    <?php endif; ?>

<?php elseif ($tab === 'manufacturers'):
    $rows = DB::all('SELECT m.*, (SELECT COUNT(*) FROM asset_types t WHERE t.manufacturer_id = m.id) AS n FROM manufacturers m ORDER BY m.name');
    $form = fn (?array $r) => assets_modal(
        'manufacturers-modal-' . ($r['id'] ?? 'new'),
        $r ? 'Edit manufacturer' : 'New manufacturer',
        $self,
        assets_modal_input('name', 'Name', $r['name'] ?? '', 'm' . ($r['id'] ?? 'new'), ['required' => true, 'maxlength' => 190])
            . assets_modal_input('website', 'Website', $r['website'] ?? '', 'm' . ($r['id'] ?? 'new'), ['type' => 'url', 'maxlength' => 255, 'placeholder' => 'https://'])
            . assets_modal_textarea('notes', 'Notes', $r['notes'] ?? '', 'm' . ($r['id'] ?? 'new')),
        ['action' => 'manufacturer_save', 'id' => $r['id'] ?? '']
    );
    $modals .= $form(null);
    ?>
    <?php if (!$rows): ?>
        <div class="card-body"><?= empty_state('No manufacturers', 'Add manufacturers here, or enter a new name in the product form.', 'building-factory') ?></div>
    <?php else: ?>
        <div class="card-body border-bottom py-2">
            <div class="input-icon"><span class="input-icon-addon"><?= icon('search') ?></span>
                <input type="search" class="form-control form-control-sm" placeholder="Filter manufacturers…" data-filter="#manufacturers tbody tr"></div>
        </div>
        <div class="table-responsive">
            <table class="table table-vcenter card-table" id="manufacturers">
                <thead><tr><th>Manufacturer</th><th>Website</th><th>Notes</th><th class="text-end">Products</th><th class="w-1"></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r): $modals .= $form($r); ?>
                    <tr>
                        <td><div class="d-flex align-items-center"><span class="avatar avatar-sm me-2" style="background-color: #2fb34422; color: #2fb344"><?= e(initials($r['name'])) ?></span><span class="fw-bold"><?= e($r['name']) ?></span></div></td>
                        <td><?php if ($r['website']): ?><a href="<?= e($r['website']) ?>" target="_blank" rel="noopener"><?= icon('external-link', 'me-1') ?><?= e(parse_url($r['website'], PHP_URL_HOST) ?: $r['website']) ?></a><?php else: ?><span class="text-secondary">—</span><?php endif; ?></td>
                        <td class="text-secondary"><?= e(truncate($r['notes'] ?? '', 60)) ?></td>
                        <td class="text-end"><a href="<?= e(url('assets/types', ['manufacturer' => $r['id']])) ?>" class="badge bg-green-lt"><?= (int) $r['n'] ?></a></td>
                        <td><div class="btn-list flex-nowrap">
                            <a href="#" class="btn btn-sm btn-icon" data-bs-toggle="modal" data-bs-target="#manufacturers-modal-<?= (int) $r['id'] ?>" title="Edit" aria-label="Edit"><?= icon('edit') ?></a>
                            <?= (int) $r['n'] === 0 ? post_button($self, '', 'trash', 'btn-sm btn-ghost-danger btn-icon', ['action' => 'manufacturer_delete', 'id' => $r['id']], 'Delete manufacturer ' . $r['name'] . '?') : '' ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

<?php elseif ($tab === 'statuses'):
    $rows = DB::all('SELECT s.*, (SELECT COUNT(*) FROM project_assets pa WHERE pa.assignment_status_id = s.id) AS n FROM assignment_statuses s ORDER BY s.sort_order, s.name');
    $form = fn (?array $r) => assets_modal(
        'statuses-modal-' . ($r['id'] ?? 'new'),
        $r ? 'Edit assignment status' : 'New assignment status',
        $self,
        assets_modal_input('name', 'Name', $r['name'] ?? '', 's' . ($r['id'] ?? 'new'), ['required' => true, 'maxlength' => 120, 'placeholder' => 'e.g. Packed, Dispatched, Returned'])
            . assets_modal_color('color', 'Colour', $r['color'] ?? '#2fb344', 's' . ($r['id'] ?? 'new')),
        ['action' => 'status_save', 'id' => $r['id'] ?? '']
    );
    $modals .= $form(null);
    ?>
    <div class="card-body border-bottom py-2 text-secondary small"><?= icon('arrows-sort', 'me-1') ?>Statuses track each asset through a project (e.g. prep → packed → dispatched → returned). Drag to reorder.</div>
    <?php if (!$rows): ?>
        <div class="card-body"><?= empty_state('No assignment statuses', 'Add the steps an asset goes through on a project.', 'list-check') ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead><tr><th class="w-1"></th><th>Status</th><th class="text-end">In use</th><th class="w-1"></th></tr></thead>
                <tbody data-sortable data-sort-url="<?= e(url('sort')) ?>" data-sort-table="assignment_statuses">
                <?php foreach ($rows as $r): $modals .= $form($r); ?>
                    <tr data-id="<?= (int) $r['id'] ?>">
                        <td><span class="sortable-handle cursor-move text-secondary"><?= icon('grip-vertical') ?></span></td>
                        <td><?= status_dot($r['color']) ?> <span class="ms-1 fw-bold"><?= e($r['name']) ?></span> <span class="ms-2"><?= badge($r['name'], $r['color']) ?></span></td>
                        <td class="text-end"><span class="badge bg-secondary-lt"><?= (int) $r['n'] ?></span></td>
                        <td><div class="btn-list flex-nowrap">
                            <a href="#" class="btn btn-sm btn-icon" data-bs-toggle="modal" data-bs-target="#statuses-modal-<?= (int) $r['id'] ?>" title="Edit" aria-label="Edit"><?= icon('edit') ?></a>
                            <?= (int) $r['n'] === 0 ? post_button($self, '', 'trash', 'btn-sm btn-ghost-danger btn-icon', ['action' => 'status_delete', 'id' => $r['id']], 'Delete status ' . $r['name'] . '?') : '' ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

<?php else: ?>
    <form method="post" action="<?= e($self) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="tagging">
        <div class="card-body">
            <div class="row">
                <div class="col-lg-7">
                    <p class="text-secondary">New assets are suggested the next free tag made from a prefix and a zero-padded number. Existing tags are never changed.</p>
                    <div class="row">
                        <div class="col-md-6"><?= form_input('tag_prefix', 'Tag prefix', setting('assets.tag_prefix', 'A-'), ['required' => true, 'maxlength' => 20, 'icon' => 'tag', 'hint' => 'Letters, digits and - _ / .']) ?></div>
                        <div class="col-md-6"><?= form_input('tag_padding', 'Number of digits', setting('assets.tag_padding', '4'), ['type' => 'number', 'min' => '1', 'max' => '10', 'required' => true, 'hint' => 'e.g. 4 → 0042']) ?></div>
                    </div>
                </div>
                <div class="col-lg-5">
                    <div class="card card-sm bg-green-lt">
                        <div class="card-body text-center">
                            <div class="text-secondary small text-uppercase">Next asset tag</div>
                            <div class="display-6 font-monospace fw-bold my-2"><?= e(next_asset_tag()) ?></div>
                            <div class="text-secondary small"><?= (int) DB::value('SELECT COUNT(*) FROM assets') ?> tags issued so far</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="card-footer text-end"><button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save tagging</button></div>
    </form>
<?php endif; ?>
</div>
<?= $modals ?>
