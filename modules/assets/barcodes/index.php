<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';
require_once __DIR__ . '/_render.php';

$types = assets_barcode_types();

// scan lookup: barcode -> asset / location, falling back to asset tag or serial
$scan = trim((string) query('scan', ''));
if ($scan !== '') {
    [$hits, $assetIds, $locationIds] = DB::transaction(function () use ($scan) {
        assets_lock_identifiers();
        $hits = DB::all(
            'SELECT b.asset_id, b.location_id FROM asset_barcodes b LEFT JOIN assets a ON a.id = b.asset_id
              WHERE b.value = ? AND (b.asset_id IS NULL OR a.deleted_at IS NULL)',
            [$scan]
        );
        $assetIds = array_values(array_unique(array_filter(array_map('intval', array_column($hits, 'asset_id')))));
        $locationIds = array_values(array_unique(array_filter(array_map('intval', array_column($hits, 'location_id')))));
        $tagIds = array_map('intval', array_column(DB::all('SELECT id FROM assets WHERE deleted_at IS NULL AND (tag = ? OR serial = ?)', [$scan, $scan]), 'id'));
        return [$hits, array_values(array_unique(array_merge($assetIds, $tagIds))), $locationIds];
    });
    if (count($assetIds) + count($locationIds) > 1) {
        flash('warning', 'This code matches multiple records. Select the intended stock record from the results.');
        redirect('assets/types', ['q' => $scan]);
    }
    $b = $hits[0] ?? null;
    if ($b && $b['asset_id']) {
        redirect('assets/items/' . (int) $b['asset_id']);
    }
    if ($b && $b['location_id']) {
        redirect('projects/locations/' . (int) $b['location_id']);
    }
    if ($assetIds) {
        redirect('assets/items/' . $assetIds[0]);
    }
    flash('warning', $b ? 'Barcode "' . $scan . '" is registered but not attached to anything.' : 'Nothing found for "' . $scan . '".');
    redirect('assets/barcodes', $b ? ['q' => $scan] : []);
}

if (is_post()) {
    require_perm('assets.edit');
    switch ((string) input('action')) {
        case 'add':
            $data = [
                'value'       => str_in('value', 190),
                'type'        => enum_in('barcode_format', array_keys($types), assets_barcode_format()),
                'asset_id'    => id_in('asset_id'),
                'location_id' => id_in('location_id'),
                'notes'       => str_in('notes', 255) ?: null,
            ];
            $errors = [];
            if ($data['value'] === '') {
                $errors['value'] = 'Enter or scan the barcode value.';
            }
            if ($data['asset_id'] && !DB::value('SELECT 1 FROM assets WHERE id = ? AND deleted_at IS NULL', [$data['asset_id']])) {
                $errors['asset_id'] = 'Choose a valid asset.';
            }
            if ($data['location_id'] && !DB::value('SELECT 1 FROM locations WHERE id = ?', [$data['location_id']])) {
                $errors['location_id'] = 'Choose a valid location.';
            }
            if ($data['asset_id'] && $data['location_id']) {
                $errors['location_id'] = 'A barcode can belong to an asset or a location, not both.';
            }
            if (!$errors) {
                try { assets_barcode_svg($data['value'], $data['type']); }
                catch (DomainException $ex) { $errors['value'] = $ex->getMessage(); }
            }
            if ($errors) {
                fail_back($errors, 'assets/barcodes');
            }
            $bid = DB::transaction(function () use ($data) {
                assets_lock_identifiers();
                if (assets_barcode_collision($data['value'], $data['asset_id'], $data['type'])) {
                    return null;
                }
                $bid = DB::insert('asset_barcodes', $data);
                if ($data['asset_id']) {
                    audit('asset.barcode_add', 'asset', $data['asset_id'], ['barcode' => $data['value'], 'barcode_id' => $bid]);
                } else {
                    audit('barcode.create', 'barcode', $bid, ['barcode' => $data['value'], 'location' => $data['location_id']]);
                }
                return $bid;
            });
            if (!$bid) { fail_back(['value' => 'This barcode conflicts with another identifier or is already registered for this format.'], 'assets/barcodes'); }
            flash('success', 'Barcode ' . $data['value'] . ' added.');
            redirect('assets/barcodes');
        case 'product_type':
            $productId = id_in('asset_type_id');
            $posted = input('product_barcode_type', '');
            if (!$productId || !DB::value('SELECT 1 FROM asset_types WHERE id = ?', [$productId])) {
                fail_back(['asset_type_id' => 'Choose a valid product.'], 'assets/barcodes');
            }
            if (!is_string($posted) || ($posted !== '' && !isset($types[$posted]))) {
                fail_back(['product_barcode_type' => 'Choose a valid barcode type.'], 'assets/barcodes');
            }
            try {
                $result = assets_change_product_barcode_type($productId, $posted === '' ? null : $posted);
            } catch (DomainException $ex) {
                fail_back(['product_barcode_type' => $ex->getMessage()], 'assets/barcodes');
            }
            flash('success', 'Product barcode type set to ' . $types[$result['to']] . '; ' . $result['barcodes'] . ' stock barcode' . ($result['barcodes'] === 1 ? '' : 's') . ' updated.');
            redirect('assets/barcodes');
        case 'delete':
            $removed = DB::transaction(function () {
                assets_lock_identifiers();
                $b = DB::one('SELECT * FROM asset_barcodes WHERE id = ?', [id_in('barcode_id') ?? 0]);
                if (!$b) { return false; }
                if (!assets_can_remove_barcode($b)) { return false; }
                DB::delete('asset_barcodes', ['id' => $b['id']]);
                if ($b['asset_id']) {
                    audit('asset.barcode_remove', 'asset', (int) $b['asset_id'], ['barcode' => $b['value']]);
                } else {
                    audit('barcode.delete', 'barcode', (int) $b['id'], ['barcode' => $b['value']]);
                }
                return true;
            });
            flash($removed ? 'success' : 'warning', $removed ? 'Barcode deleted.' : 'Barcode not found or it is the last barcode for structured stock.');
            back('assets/barcodes');
    }
    redirect('assets/barcodes');
}

page(['title' => 'Barcodes', 'actions' => btn('Preview / print labels', url('assets/barcodes/labels', ['q' => str_in('q', 120, 'get')]), 'printer')]);

$q = trim((string) query('q', ''));
$show = enum_in('show', ['all', 'assets', 'locations', 'unassigned'], 'all', 'get');
$type = enum_in('kind', array_keys($types), null, 'get');
$where = [];
$params = [];
if ($q !== '') {
    $where[] = '(b.value LIKE :q1 OR b.notes LIKE :q2 OR a.tag LIKE :q3 OR t.name LIKE :q4 OR l.name LIKE :q5)';
    $params += ['q1' => DB::like($q), 'q2' => DB::like($q), 'q3' => DB::like($q), 'q4' => DB::like($q), 'q5' => DB::like($q)];
}
if ($show === 'assets') {
    $where[] = 'b.asset_id IS NOT NULL';
} elseif ($show === 'locations') {
    $where[] = 'b.location_id IS NOT NULL';
} elseif ($show === 'unassigned') {
    $where[] = 'b.asset_id IS NULL AND b.location_id IS NULL';
}
if ($type) {
    $where[] = 'b.type = :type';
    $params['type'] = $type;
}
$w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$from = 'FROM asset_barcodes b LEFT JOIN assets a ON a.id = b.asset_id LEFT JOIN asset_types t ON t.id = a.asset_type_id
         LEFT JOIN asset_categories c ON c.id = t.category_id LEFT JOIN locations l ON l.id = b.location_id';
$sort = sort_sql(['value' => 'b.value', 'type' => 'b.type', 'asset' => 'a.tag', 'created' => 'b.created_at'], 'created', 'desc');
$p = paginate(
    "SELECT COUNT(*) $from $w",
    "SELECT b.*, a.tag, a.deleted_at AS asset_deleted, t.name AS type_name, t.barcode_type AS product_barcode_type, c.color, c.icon, l.name AS location $from $w {$sort[0]}, b.id DESC",
    $params
);
$counts = DB::one('SELECT COUNT(*) AS total, SUM(asset_id IS NOT NULL) AS assets, SUM(location_id IS NOT NULL) AS locations, SUM(asset_id IS NULL AND location_id IS NULL) AS unassigned FROM asset_barcodes');
$canEdit = can('assets.edit');
$preAsset = [];
if (old('asset_id') && ($r = DB::one('SELECT a.id, a.tag, t.name FROM assets a JOIN asset_types t ON t.id = a.asset_type_id WHERE a.id = ?', [(int) old('asset_id')]))) {
    $preAsset[$r['id']] = $r['tag'] . ' – ' . $r['name'];
}
$filterLink = fn (string $key, string $label, int $n) => '<a href="' . e(url_with(['show' => $key === 'all' ? null : $key, 'page' => null])) . '" class="btn btn-sm' . ($show === $key ? ' btn-primary' : '') . '">' . e($label) . ' <span class="badge ms-1' . ($show === $key ? ' bg-white text-primary' : ' bg-secondary-lt') . '">' . $n . '</span></a>';
?>
<div class="row row-cards mb-3">
    <div class="col-lg-<?= $canEdit ? '5' : '12' ?>">
        <div class="card card-md h-100" style="background: linear-gradient(135deg, #2fb34422, transparent)">
            <div class="card-body">
                <h3 class="card-title"><?= icon('scan', 'me-2') ?>Scan lookup</h3>
                <p class="text-secondary">Scan or type a barcode, tag or serial number to jump straight to it.</p>
                <form method="get" data-no-loader>
                    <div class="input-group input-group-lg">
                        <span class="input-group-text"><?= icon('barcode') ?></span>
                        <input type="search" name="scan" class="form-control" placeholder="Scan now…" autofocus autocomplete="off" aria-label="Barcode to look up">
                        <button class="btn btn-primary" type="submit"><?= icon('arrow-right') ?> Go</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php if ($canEdit): ?>
        <div class="col-lg-7">
            <form method="post" class="card h-100">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <div class="card-header"><h3 class="card-title"><?= icon('plus', 'me-2') ?>Register a barcode</h3></div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-7"><?= form_input('value', 'Value', '', ['required' => true, 'maxlength' => 190, 'icon' => 'barcode', 'placeholder' => 'Scan or type…']) ?></div>
                        <div class="col-md-5"><?= form_select('barcode_format', 'Barcode type', $types, assets_barcode_format(), ['hint' => 'Defaults to the organisation barcode format. Existing labels retain their format.']) ?></div>
                        <div class="col-md-6"><?= form_select('asset_id', 'Asset', $preAsset, null, ['empty' => '— None —', 'remote' => assets_remote_url(), 'placeholder' => 'Search assets…']) ?></div>
                        <div class="col-md-6"><?= form_select('location_id', 'or Location', assets_location_options(), null, ['empty' => '— None —']) ?></div>
                        <div class="col-12"><?= form_input('notes', 'Notes', '', ['maxlength' => 255, 'wrap_class' => 'mb-0', 'hint' => 'Leave asset and location empty to pre-register spare labels.']) ?></div>
                    </div>
                </div>
                <div class="card-footer text-end"><button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Add barcode</button></div>
            </form>
        </div>
    <?php endif; ?>
</div>
<?php if ($canEdit): ?>
<form method="post" class="card mb-3">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="product_type">
    <div class="card-header"><h3 class="card-title"><?= icon('barcode', 'me-2') ?>Product barcode type</h3></div>
    <div class="card-body">
        <p class="text-secondary">Choose the symbology for one product's generated stock barcodes. Existing generated barcodes are retyped only when every value can be encoded; SKU aliases keep their type.</p>
        <div class="row">
            <div class="col-md-7"><?= form_select('asset_type_id', 'Product', assets_type_options(), old('asset_type_id'), ['empty' => '— Choose product —', 'required' => true]) ?></div>
            <div class="col-md-5"><?= form_select('product_barcode_type', 'Barcode type', $types, old('product_barcode_type'), ['empty' => 'Organisation default (' . $types[assets_barcode_format()] . ')']) ?></div>
        </div>
    </div>
    <div class="card-footer text-end"><button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Change product barcode type</button></div>
</form>
<?php endif; ?>

<div class="card">
    <div class="card-header flex-wrap gap-2">
        <div class="btn-list">
            <?= $filterLink('all', 'All', (int) $counts['total']) ?>
            <?= $filterLink('assets', 'On assets', (int) $counts['assets']) ?>
            <?= $filterLink('locations', 'On locations', (int) $counts['locations']) ?>
            <?= $filterLink('unassigned', 'Unassigned', (int) $counts['unassigned']) ?>
        </div>
        <form method="get" class="ms-auto d-flex gap-2" data-no-loader>
            <?php if ($show !== 'all'): ?><input type="hidden" name="show" value="<?= e($show) ?>"><?php endif; ?>
            <div style="min-width: 10rem"><?= form_select('kind', '', ['' => 'All types'] + $types, $type ?? '', ['autosubmit' => true, 'wrap_class' => 'mb-0']) ?></div>
            <div class="input-icon">
                <span class="input-icon-addon"><?= icon('search') ?></span>
                <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search barcodes…">
            </div>
        </form>
    </div>
    <?php if (!$p['rows']): ?>
        <div class="card-body"><?= empty_state('No barcodes found', $q !== '' || $show !== 'all' || $type ? 'Try a different search or filter.' : 'Register barcodes and QR codes to make scanning work.', 'barcode') ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table table-hover">
                <thead><tr>
                    <?= sort_th('Barcode', 'value', $sort) ?>
                    <?= sort_th('Type', 'type', $sort) ?>
                    <?= sort_th('Attached to', 'asset', $sort) ?>
                    <th>Notes</th>
                    <?= sort_th('Added', 'created', $sort) ?>
                    <th class="w-1"></th>
                </tr></thead>
                <tbody>
                <?php foreach ($p['rows'] as $b): ?>
                    <tr>
                        <td class="font-monospace fw-bold"><a href="<?= e(url('assets/barcodes/labels', ['barcode' => $b['id']])) ?>"><img src="<?= e(url('assets/barcodes/' . $b['id'] . '/svg')) ?>" alt="<?= e($b['value']) ?>" loading="lazy" style="max-width:220px;max-height:72px;background:white"></a><div><?= e($b['value']) ?></div></td>
                        <td><?= badge($types[$b['type']] ?? $b['type'], '#2fb344') ?></td>
                        <td>
                            <?php if ($b['asset_id']): ?>
                                <a href="<?= e(url('assets/items/' . (int) $b['asset_id'])) ?>" class="d-flex align-items-center text-reset">
                                    <span class="me-2"><?= assets_cat_avatar($b['icon'], $b['color']) ?></span>
                                    <span><span class="fw-bold"><?= e($b['tag']) ?></span><span class="d-block small text-secondary"><?= e($b['type_name']) ?><?= $b['product_barcode_type'] !== null && isset($types[$b['product_barcode_type']]) ? ' · ' . e($types[$b['product_barcode_type']]) : '' ?></span></span></a>
                                <?= $b['asset_deleted'] ? badge('Deleted asset', '#d63939') : '' ?>
                            <?php elseif ($b['location_id']): ?>
                                <a href="<?= e(url('projects/locations/' . (int) $b['location_id'])) ?>" class="text-reset"><?= icon('map-pin', 'me-1') ?><?= e($b['location']) ?></a>
                            <?php else: ?>
                                <span class="badge bg-yellow-lt"><?= icon('unlink', 'me-1') ?>Unassigned</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-secondary"><?= e(truncate($b['notes'] ?? '', 60)) ?></td>
                        <td class="text-secondary"><?= e(fmt_date($b['created_at'])) ?></td>
                        <td><?= btn('Print', url('assets/barcodes/labels', ['barcode' => $b['id']]), 'printer', 'btn-sm') ?><?= $canEdit ? post_button(url('assets/barcodes'), '', 'trash', 'btn-sm btn-ghost-danger btn-icon', ['action' => 'delete', 'barcode_id' => $b['id']], 'Delete barcode ' . $b['value'] . '?') : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pagination($p) ?>
    <?php endif; ?>
</div>
