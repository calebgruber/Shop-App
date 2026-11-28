<?php
defined('APP_ROOT') || exit;
require_perm('assets.create');
require_once __DIR__ . '/../_lib.php';
require __DIR__ . '/_save.php';

page(['title' => 'New asset', 'back' => url('assets/items'), 'menu' => 'items']);

if (is_post()) {
    [$data, $errors] = asset_form_data();
    $mode = DB::value('SELECT tracking_mode FROM asset_types WHERE id = ?', [$data['asset_type_id']]) ?: 'serial';
    $qty = isset($_POST['quantity']) ? int_in('quantity') : 1;
    if ($qty === null || $qty < 1 || $qty > ($mode === 'serial' ? 100 : 1000000)) {
        $errors['quantity'] = 'Quantity exceeds the allowed range for this tracking mode.';
    }
    if ($errors) {
        fail_back($errors);
    }
    try {
    $ids = DB::transaction(function () use ($data, $qty, $mode) {
        $current = DB::one('SELECT id, tracking_mode FROM asset_types WHERE id = ? FOR UPDATE', [$data['asset_type_id']]);
        if (!$current || $current['tracking_mode'] !== $mode) {
            throw new DomainException('The product tracking mode changed. Reload and create stock again.');
        }
        $ids = [];
        $tag = $data['tag'];
        for ($i = 0; $i < ($mode === 'serial' ? $qty : 1); $i++) {
            $row = $data;
            if (assets_identifier_collision($tag)) {
                $tag = assets_increment_tag($tag);
            }
            $row['tag'] = $tag;
            if ($i > 0 || $row['serial'] === null) {
                $row['serial'] = $tag;
                while (DB::value('SELECT 1 FROM assets WHERE serial = ?', [$row['serial']])) {
                    $row['serial'] = 'S-' . bin2hex(random_bytes(12));
                }
            }
            $row['quantity'] = $mode === 'serial' ? 1 : $qty;
            $ids[] = $id = DB::insert('assets', $row);
            assets_attach_generated_barcode($id);
            audit('asset.create', 'asset', $id, ['tag' => $tag, 'type' => $data['asset_type_id']]);
            $tag = assets_increment_tag($tag);
        }
        return $ids;
    });
    } catch (DomainException $ex) {
        fail_back(['asset_type_id' => $ex->getMessage()]);
    }
    if (count($ids) > 1) {
        flash('success', count($ids) . ' assets created.');
        redirect('assets/items', ['type' => $data['asset_type_id'], 'sort' => 'created', 'dir' => 'desc']);
    }
    flash('success', 'Stock created with tags, identifiers and barcodes.');
    redirect('assets/items/' . $ids[0]);
}

$typeId = (int) query('type', 0);
$type = $typeId ? DB::one('SELECT * FROM asset_types WHERE id = ?', [$typeId]) : null;
if (!$type && old('asset_type_id')) {
    $type = DB::one('SELECT * FROM asset_types WHERE id = ?', [(int) old('asset_type_id')]);
}

if (!$type):
    $types = assets_type_options();
    ?>
    <div class="row justify-content-center">
        <div class="col-lg-6">
            <div class="card">
                <div class="card-body">
                    <?php if (!$types): ?>
                        <?= empty_state('No products yet', 'Create a product / model in the catalogue before adding stock.', 'category', btn('New product / model', url('assets/types/new'), 'plus')) ?>
                    <?php else: ?>
                        <div class="text-center mb-3">
                            <span class="avatar avatar-lg mb-2" style="background-color: <?= e(module_color()) ?>22; color: <?= e(module_color()) ?>"><?= icon('category', 'icon') ?></span>
                            <h3>What kind of asset is it?</h3>
                            <p class="text-secondary">Pick the product / model – its tracking mode, rates, value and custom fields are used as defaults.</p>
                        </div>
                        <form method="get" data-no-loader>
                            <?= form_select('type', 'Product / model', $types, null, ['empty' => '', 'placeholder' => 'Search the catalogue…', 'autosubmit' => true, 'required' => true]) ?>
                            <button type="submit" class="btn btn-primary w-100"><?= icon('arrow-right') ?> Continue</button>
                        </form>
                        <div class="text-center mt-3"><a href="<?= e(url('assets/types/new')) ?>" class="small"><?= icon('plus') ?> Create a new product instead</a></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php
    return;
endif;

$asset = [];
require __DIR__ . '/_form.php';
