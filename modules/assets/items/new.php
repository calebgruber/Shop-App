<?php
defined('APP_ROOT') || exit;
require_perm('assets.create');
require_once __DIR__ . '/../_lib.php';
require __DIR__ . '/_save.php';

page(['title' => 'New asset', 'back' => url('assets/items'), 'menu' => 'items']);

if (is_post()) {
    [$data, $errors] = asset_form_data();
    $qty = int_in('quantity', 1) ?? 1;
    if ($qty < 1 || $qty > 100) {
        $errors['quantity'] = 'Create between 1 and 100 copies.';
    }
    if ($errors) {
        fail_back($errors);
    }
    $ids = DB::transaction(function () use ($data, $qty) {
        $ids = [];
        $tag = $data['tag'];
        for ($i = 0; $i < $qty; $i++) {
            $row = $data;
            $row['tag'] = $tag;
            if ($i > 0) {
                $row['serial'] = null;
            }
            $ids[] = $id = DB::insert('assets', $row);
            audit('asset.create', 'asset', $id, ['tag' => $tag, 'type' => $data['asset_type_id']]);
            $tag = assets_increment_tag($tag);
        }
        return $ids;
    });
    if (count($ids) > 1) {
        flash('success', count($ids) . ' assets created.');
        redirect('assets/items', ['type' => $data['asset_type_id'], 'sort' => 'created', 'dir' => 'desc']);
    }
    flash('success', 'Asset created.');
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
                        <?= empty_state('No asset types yet', 'Every asset belongs to a type in the catalogue. Create a type first.', 'category', btn('New asset type', url('assets/types/new'), 'plus')) ?>
                    <?php else: ?>
                        <div class="text-center mb-3">
                            <span class="avatar avatar-lg mb-2" style="background-color: <?= e(module_color()) ?>22; color: <?= e(module_color()) ?>"><?= icon('category', 'icon') ?></span>
                            <h3>What kind of asset is it?</h3>
                            <p class="text-secondary">Pick the catalogue type – its rates, value and custom fields are used as defaults.</p>
                        </div>
                        <form method="get" data-no-loader>
                            <?= form_select('type', 'Asset type', $types, null, ['empty' => '', 'placeholder' => 'Search the catalogue…', 'autosubmit' => true, 'required' => true]) ?>
                            <button type="submit" class="btn btn-primary w-100"><?= icon('arrow-right') ?> Continue</button>
                        </form>
                        <div class="text-center mt-3"><a href="<?= e(url('assets/types/new')) ?>" class="small"><?= icon('plus') ?> Create a new type instead</a></div>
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
