<?php
defined('APP_ROOT') || exit;
require_perm('assets.settings');
require_once __DIR__ . '/../_lib.php';

$tab = enum_in('tab', ['categories', 'manufacturers', 'statuses', 'tagging'], 'categories', 'get');
$back = fn (string $t) => redirect('assets/settings', ['tab' => $t]);

if (is_post()) {
    $action = (string) input('action');
    $id = id_in('id');
    switch ($action) {
        case 'category_save':
            $data = [
                'name'  => str_in('name', 120),
                'icon'  => preg_replace('/[^a-z0-9-]/', '', strtolower(str_in('icon', 60))) ?: 'box',
                'color' => color_in('color', '#2fb344'),
            ];
            if ($data['name'] === '') {
                flash('danger', 'A category needs a name.');
                $back('categories');
            }
            if ($id) {
                $row = DB::one('SELECT * FROM asset_categories WHERE id = ?', [$id]) ?? abort(404);
                DB::update('asset_categories', $data, ['id' => $id]);
                audit('asset_category.update', 'asset_category', $id, ['changed' => assets_changed($data, $row)]);
            } else {
                $data['sort_order'] = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM asset_categories');
                $id = DB::insert('asset_categories', $data);
                audit('asset_category.create', 'asset_category', $id, ['name' => $data['name']]);
            }
            flash('success', 'Category saved.');
            $back('categories');
        case 'category_delete':
            $n = (int) DB::value('SELECT COUNT(*) FROM asset_types WHERE category_id = ?', [(int) $id]);
            if ($n) {
                flash('danger', 'This category is used by ' . $n . ' asset type' . ($n === 1 ? '' : 's') . ' and cannot be deleted.');
            } elseif ($row = DB::one('SELECT * FROM asset_categories WHERE id = ?', [(int) $id])) {
                DB::delete('asset_categories', ['id' => $id]);
                audit('asset_category.delete', 'asset_category', $id, ['name' => $row['name']]);
                flash('success', 'Category deleted.');
            }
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
                flash('danger', 'This manufacturer is used by ' . $n . ' asset type' . ($n === 1 ? '' : 's') . ' and cannot be deleted.');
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
    $rows = DB::all('SELECT c.*, (SELECT COUNT(*) FROM asset_types t WHERE t.category_id = c.id) AS n FROM asset_categories c ORDER BY c.sort_order, c.name');
    $form = fn (?array $r) => assets_modal(
        'categories-modal-' . ($r['id'] ?? 'new'),
        $r ? 'Edit category' : 'New category',
        $self,
        assets_modal_input('name', 'Name', $r['name'] ?? '', 'c' . ($r['id'] ?? 'new'), ['required' => true, 'maxlength' => 120])
            . '<div class="row"><div class="col-md-7">' . assets_modal_icon('icon', 'Icon', $r['icon'] ?? 'box', 'c' . ($r['id'] ?? 'new')) . '</div>'
            . '<div class="col-md-5">' . assets_modal_color('color', 'Colour', $r['color'] ?? '#2fb344', 'c' . ($r['id'] ?? 'new')) . '</div></div>',
        ['action' => 'category_save', 'id' => $r['id'] ?? '']
    );
    $modals .= $form(null);
    ?>
    <div class="card-body border-bottom py-2 text-secondary small"><?= icon('arrows-sort', 'me-1') ?>Drag rows to change the order used in lists, pickers and charts.</div>
    <?php if (!$rows): ?>
        <div class="card-body"><?= empty_state('No categories', 'Categories group asset types, e.g. Lighting, Sound, Staging.', 'category') ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead><tr><th class="w-1"></th><th>Category</th><th>Icon</th><th class="text-end">Asset types</th><th class="w-1"></th></tr></thead>
                <tbody data-sortable data-sort-url="<?= e(url('sort')) ?>" data-sort-table="asset_categories">
                <?php foreach ($rows as $r): $modals .= $form($r); ?>
                    <tr data-id="<?= (int) $r['id'] ?>">
                        <td><span class="sortable-handle cursor-move text-secondary"><?= icon('grip-vertical') ?></span></td>
                        <td><div class="d-flex align-items-center"><span class="me-2"><?= assets_cat_avatar($r['icon'], $r['color']) ?></span><span class="fw-bold"><?= e($r['name']) ?></span></div></td>
                        <td class="text-secondary font-monospace small"><?= e($r['icon']) ?></td>
                        <td class="text-end"><a href="<?= e(url('assets/types', ['category' => $r['id']])) ?>" class="badge bg-green-lt"><?= (int) $r['n'] ?></a></td>
                        <td><div class="btn-list flex-nowrap">
                            <a href="#" class="btn btn-sm btn-icon" data-bs-toggle="modal" data-bs-target="#categories-modal-<?= (int) $r['id'] ?>" title="Edit" aria-label="Edit"><?= icon('edit') ?></a>
                            <?= (int) $r['n'] === 0 ? post_button($self, '', 'trash', 'btn-sm btn-ghost-danger btn-icon', ['action' => 'category_delete', 'id' => $r['id']], 'Delete category ' . $r['name'] . '?') : '' ?>
                        </div></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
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
        <div class="card-body"><?= empty_state('No manufacturers', 'Add manufacturers here, or type a new name straight into the asset type form.', 'building-factory') ?></div>
    <?php else: ?>
        <div class="card-body border-bottom py-2">
            <div class="input-icon"><span class="input-icon-addon"><?= icon('search') ?></span>
                <input type="search" class="form-control form-control-sm" placeholder="Filter manufacturers…" data-filter="#manufacturers tbody tr"></div>
        </div>
        <div class="table-responsive">
            <table class="table table-vcenter card-table" id="manufacturers">
                <thead><tr><th>Manufacturer</th><th>Website</th><th>Notes</th><th class="text-end">Asset types</th><th class="w-1"></th></tr></thead>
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
