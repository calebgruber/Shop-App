<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';
require_once __DIR__ . '/_render.php';
if (is_post()) { abort(405); }
$assetId = id_in('asset', 'get');
$productId = id_in('product', 'get');
$barcodeId = id_in('barcode', 'get');
$copies = int_in('copies', 1, 'get');
if ($copies === null || $copies < 1 || $copies > 20) { abort(422, 'Choose between 1 and 20 copies.'); }
$where = ['(b.asset_id IS NULL OR a.deleted_at IS NULL)'];
$params = [];
foreach (['asset' => ['b.asset_id', $assetId], 'product' => ['a.asset_type_id', $productId], 'barcode' => ['b.id', $barcodeId]] as $key => [$column, $id]) {
    if ($id) { $where[] = $column . ' = :' . $key; $params[$key] = $id; }
}
$q = str_in('q', 120, 'get');
if ($q !== '') {
    $where[] = '(b.value LIKE :q1 OR a.tag LIKE :q2 OR t.name LIKE :q3)';
    $params += ['q1' => DB::like($q), 'q2' => DB::like($q), 'q3' => DB::like($q)];
}
$rows = DB::all(
    'SELECT b.*, a.tag, a.serial, t.name AS product, l.name AS location
     FROM asset_barcodes b LEFT JOIN assets a ON a.id = b.asset_id LEFT JOIN asset_types t ON t.id = a.asset_type_id
     LEFT JOIN locations l ON l.id = b.location_id WHERE ' . implode(' AND ', $where) . ' ORDER BY t.name, a.tag, b.id LIMIT 201', $params
);
if (count($rows) * $copies > 200) { abort(422, 'Limit each print run to 200 labels. Filter by product, stock record or barcode.'); }
page(['title' => 'Stock barcode labels', 'menu' => 'barcodes', 'actions' => '<button type="button" class="btn btn-primary" id="print-stock-labels">' . icon('printer') . ' Print labels</button>']);
?>
<style nonce="<?= e(csp_nonce()) ?>">
.inventory-labels{display:grid;grid-template-columns:repeat(auto-fill,minmax(90mm,1fr));gap:5mm}
.inventory-label{border:1px solid #ddd;background:#fff;color:#000;padding:4mm;text-align:center;break-inside:avoid}
.inventory-label-symbol svg{max-width:100%;height:auto;max-height:38mm}
.inventory-label-value{font-family:monospace;overflow-wrap:anywhere}
@media print{
@page{size:A4;margin:10mm}
body{background:#fff!important}.navbar,.page-header,.page-footer,footer,.no-stock-print,.alert{display:none!important}
.page,.page-wrapper,.container-xl,.page-body{margin:0!important;padding:0!important;display:block!important;width:auto!important;max-width:none!important}
.inventory-labels{grid-template-columns:repeat(2,minmax(0,1fr));gap:4mm}
.inventory-label{border:0;min-height:45mm}
}
</style>
<div class="card mb-3 no-stock-print"><div class="card-body">
    <form method="get" class="row g-2 align-items-end">
        <?php foreach (['asset' => $assetId, 'barcode' => $barcodeId] as $key => $id): if ($id): ?><input type="hidden" name="<?= e($key) ?>" value="<?= (int) $id ?>"><?php endif; endforeach; ?>
        <div class="col-md-4"><?= form_select('product', 'Product / model', assets_type_options(), $productId, ['empty' => 'All products']) ?></div>
        <div class="col-md-4"><?= form_input('q', 'Search barcode, tag or product', $q, ['type' => 'search']) ?></div>
        <div class="col-md-2"><?= form_input('copies', 'Copies per barcode', $copies, ['type' => 'number', 'min' => 1, 'max' => 20]) ?></div>
        <div class="col-md-2 mb-3"><button type="submit" class="btn">Preview</button></div>
    </form>
    <p class="text-secondary mb-0">Print at 100% scale. Labels retain each barcode's registered format. New stock uses <?= e(assets_barcode_types()[assets_barcode_format()]) ?> from organisation settings. Retail symbols here are internal identifiers, not GS1-issued retail product numbers. Maximum 200 labels per run.</p>
</div></div>
<?php if (!$rows): ?>
<div class="card"><div class="card-body"><?= empty_state('No registered barcodes', 'Create stock to generate barcodes, or register a barcode first.', 'barcode', btn('Register barcode', url('assets/barcodes'), 'plus')) ?></div></div>
<?php else: ?>
<div class="inventory-labels">
<?php foreach ($rows as $row):
    try { $svg = assets_barcode_svg($row['value'], $row['type']); $error = null; }
    catch (DomainException $ex) { $svg = ''; $error = $ex->getMessage(); }
    for ($i = 0; $i < $copies; $i++): ?>
    <section class="inventory-label">
        <strong><?= e($row['product'] ?: $row['location'] ?: 'Barcode') ?></strong>
        <?php if ($row['tag']): ?><div><?= e($row['tag']) ?><?= $row['serial'] ? ' · ' . e($row['serial']) : '' ?></div><?php endif; ?>
        <div class="inventory-label-symbol"><?= $svg ?></div>
        <?php if ($error): ?><div class="text-danger"><?= e($error) ?></div><?php endif; ?>
        <div class="inventory-label-value"><?= e($row['value']) ?></div>
        <small><?= e(assets_barcode_types()[$row['type']] ?? $row['type']) ?></small>
    </section>
<?php endfor; endforeach; ?>
</div>
<?php endif; ?>
<script nonce="<?= e(csp_nonce()) ?>">
document.getElementById('print-stock-labels').addEventListener('click', function () { window.print(); });
</script>
