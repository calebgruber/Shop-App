<?php
defined('APP_ROOT') || exit;
require_perm('assets.create');
require_once __DIR__ . '/../_csv.php';

$error = '';
$preview = null;
if (is_post()) {
    if (!csrf_valid()) { abort(419); }
    try {
        if (input('action') === 'import') {
            $saved = $_SESSION['assets_csv_preview'] ?? null;
            if (!$saved || !is_string(input('preview_token')) || !hash_equals($saved['token'], input('preview_token'))
                || $saved['expires'] < time()) {
                throw new DomainException('The preview expired. Upload your CSV again.');
            }
            $preview = assets_csv_preview($saved['rows']);
            $valid = array_values(array_filter($preview, fn ($row) => !$row['errors']));
            if (count($valid) !== count($preview) && input('skip_invalid') !== '1') {
                throw new DomainException('Correct the errors, or explicitly choose to import only valid rows.');
            }
            if (!$valid) { throw new DomainException('No valid rows to import. Correct the CSV and upload it again.'); }
            $count = assets_csv_import($valid);
            unset($_SESSION['assets_csv_preview']);
            flash('success', "$count products and quantity stock records imported. Existing products were not changed.");
            redirect('assets/types');
        } else {
            unset($_SESSION['assets_csv_preview']);
            $file = $_FILES['csv'] ?? [];
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'] ?? '')) {
                throw new DomainException('Choose a CSV file that uploaded successfully.');
            }
            if (($file['size'] ?? 0) > 2 * 1024 * 1024) { throw new DomainException('The file must be at most 2 MB.'); }
            $stream = fopen($file['tmp_name'], 'rb');
            if (!$stream) { throw new DomainException('The uploaded CSV could not be read.'); }
            try { $rows = assets_csv_parse($stream); } finally { fclose($stream); }
            $preview = assets_csv_preview($rows);
            $_SESSION['assets_csv_preview'] = ['rows' => $rows, 'token' => bin2hex(random_bytes(24)), 'expires' => time() + 1800];
        }
    } catch (DomainException $ex) {
        $error = $ex->getMessage();
    }
}
page(['title' => 'Import inventory CSV', 'back' => url('assets/types'), 'menu' => 'types']);
?>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<div class="card mb-3"><div class="card-body">
    <h2 class="card-title">Create products from CSV</h2>
    <p id="csv-help">UTF-8, comma-separated CSV, up to 2 MB / 1,000 products. Header example:<br>
        <code>category,category,name,sku,shop_quantity,unit,default_note,description</code></p>
    <p>Two category columns mean parent category and subcategory (or use <code>category,subcategory</code>).
        Only <code>name</code> and <code>shop_quantity</code> are required. Quoted commas and multiline text are supported.
        Each row creates a new bulk product and one stock record, including zero stock. Unit is saved as a custom field,
        default_note as stock notes, and SKU as a scannable QR-code alias alongside the generated stock barcode.
        Existing products are never updated; repeated SKUs are errors, not merges.</p>
    <p>Optional <code>tag</code> supplies a custom stock tag when structured tagging is off.
        With structured tagging on, categories are required and stock tags are generated from numeric category/product tags;
        existing category tags must already be valid.</p>
    <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?><input type="hidden" name="action" value="preview">
        <label class="form-label" for="inventory-csv">Inventory CSV file</label>
        <input class="form-control mb-3" type="file" id="inventory-csv" name="csv" accept=".csv,text/csv" required aria-describedby="csv-help">
        <button class="btn btn-primary" type="submit">Preview CSV</button>
    </form>
</div></div>
<?php if ($preview !== null):
    $validCount = count(array_filter($preview, fn ($row) => !$row['errors']));
    $invalidCount = count($preview) - $validCount;
?>
<div class="card"><div class="card-body">
    <h2 class="card-title">Preview: <?= $validCount ?> valid, <?= $invalidCount ?> invalid rows</h2>
    <p>No inventory has been written. Correct invalid rows in your CSV and upload again, or explicitly skip them below.</p>
    <div class="table-responsive"><table class="table">
        <caption class="visually-hidden">CSV rows and validation errors</caption>
        <thead><tr><th scope="col">CSV row</th><th scope="col">Category</th><th scope="col">Product</th><th scope="col">SKU</th><th scope="col">Stock</th><th scope="col">Result</th></tr></thead>
        <tbody><?php foreach ($preview as $row): ?><tr>
            <th scope="row"><?= (int) $row['row'] ?></th>
            <td><?= e(implode(' / ', array_filter([$row['category'], $row['subcategory']]))) ?></td>
            <td><?= e($row['name']) ?></td><td><?= e($row['sku']) ?></td><td><?= e($row['shop_quantity']) ?> <?= e($row['unit']) ?></td>
            <td><?php if ($row['errors']): ?><ul class="mb-0 text-danger"><?php foreach ($row['errors'] as $message): ?><li><?= e($message) ?></li><?php endforeach; ?></ul><?php else: ?>Ready to create<?php endif; ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
    <?php if ($validCount && isset($_SESSION['assets_csv_preview'])): ?>
    <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="import">
        <input type="hidden" name="preview_token" value="<?= e($_SESSION['assets_csv_preview']['token']) ?>">
        <?php if ($invalidCount): ?><label class="form-check mb-3"><input class="form-check-input" type="checkbox" name="skip_invalid" value="1" required><span class="form-check-label">Import only <?= $validCount ?> valid rows; skip all <?= $invalidCount ?> invalid rows.</span></label><?php endif; ?>
        <button type="submit" class="btn btn-primary">Confirm import of <?= $validCount ?> products</button>
    </form>
    <?php endif; ?>
</div></div>
<?php endif; ?>
