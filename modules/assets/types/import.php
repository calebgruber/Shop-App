<?php
defined('APP_ROOT') || exit;
require_perm('assets.create');
require_once __DIR__ . '/../_csv.php';

header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    unset($_SESSION['assets_csv_upload'], $_SESSION['assets_csv_preview']);
}

$error = '';
$preview = null;
foreach (['assets_csv_upload', 'assets_csv_preview'] as $key) {
    if (isset($_SESSION[$key]) && !assets_csv_session_valid($_SESSION[$key], $_SESSION[$key]['token'] ?? null)) {
        unset($_SESSION[$key]);
    }
}
if (is_post()) {
    if (!csrf_valid()) { abort(419); }
    try {
        if (input('action') === 'import') {
            $saved = $_SESSION['assets_csv_preview'] ?? null;
            $upload = $_SESSION['assets_csv_upload'] ?? null;
            if (!assets_csv_session_valid($saved, input('preview_token'))
                || !assets_csv_session_valid($upload, $saved['upload_token'] ?? null)) {
                throw new DomainException('The preview expired or changed. Map your columns and preview again, or upload your CSV again.');
            }
            // The posted tracking choices are part of the confirmation: exact row keys, allowlisted values.
            $rows = assets_csv_apply_tracking($saved['rows'], input('tracking'));
            $before = assets_csv_preview($saved['rows']);
            $preview = assets_csv_preview($rows);
            $newErrors = false;
            foreach ($preview as $i => $row) {
                if ($row['errors'] && !$before[$i]['errors']) { $newErrors = true; }
            }
            if ($newErrors) {
                // Never skip rows that only became invalid through an unconfirmed selection.
                $_SESSION['assets_csv_preview']['rows'] = $rows;
                $_SESSION['assets_csv_preview']['token'] = bin2hex(random_bytes(24));
                throw new DomainException('The selected tracking makes some rows invalid. Review the preview and confirm again.');
            }
            $valid = array_values(array_filter($preview, fn ($row) => !$row['errors']));
            if (count($valid) !== count($preview) && input('skip_invalid') !== '1') {
                throw new DomainException('Correct the errors, or explicitly choose to import only valid rows.');
            }
            if (!$valid) { throw new DomainException('No valid rows to import. Remap the columns or correct the CSV and upload it again.'); }
            $count = assets_csv_import($valid);
            unset($_SESSION['assets_csv_preview'], $_SESSION['assets_csv_upload']);
            $byMode = array_count_values(array_column($valid, 'tracking'));
            $summary = implode(', ', array_map(fn ($mode, $n) => $n . ' ' . $mode, array_keys($byMode), $byMode));
            $units = array_sum(array_map(fn ($row) => $row['tracking'] === 'serial' ? (int) $row['shop_quantity'] : 0, $valid));
            flash('success', "$count products imported ($summary)" . ($units ? "; $units serial units created" : '') . '. Existing products were not changed.');
            redirect('assets/types');
        } elseif (input('action') === 'map') {
            $saved = $_SESSION['assets_csv_upload'] ?? null;
            if (!assets_csv_session_valid($saved, input('upload_token'))) {
                throw new DomainException('The upload expired or changed. Upload your CSV again.');
            }
            unset($_SESSION['assets_csv_preview']);
            $mapping = assets_csv_validate_mapping(input('mapping'), count($saved['raw']['headers']));
            // Rotate the upload token too: an older mapping form cannot replace this preview.
            $_SESSION['assets_csv_upload']['mapping'] = $mapping;
            $_SESSION['assets_csv_upload']['token'] = bin2hex(random_bytes(24));
            $rows = assets_csv_map($saved['raw'], $mapping);
            $preview = assets_csv_preview($rows);
            // Rows keep their tracking choice (mapped or default bulk); confirmation may override it per row.
            $_SESSION['assets_csv_preview'] = [
                'rows' => $rows, 'token' => bin2hex(random_bytes(24)), 'expires' => $saved['expires'],
                'upload_token' => $_SESSION['assets_csv_upload']['token'],
            ];
        } elseif (input('action') === 'upload') {
            unset($_SESSION['assets_csv_preview'], $_SESSION['assets_csv_upload']);
            $file = $_FILES['csv'] ?? [];
            if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
                || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])
                || !is_string($file['name'] ?? null) || !is_int($file['size'] ?? null)) {
                throw new DomainException('Choose a CSV file or spreadsheet file that uploaded successfully.');
            }
            if ($file['size'] > 2 * 1024 * 1024) { throw new DomainException('The file must be at most 2 MB.'); }
            $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
            if (in_array($extension, ['xlsx','xlsm','xltx','xltm','xls','xlt','ods','gnumeric','xml','slk','html','htm'], true)) {
                $raw = assets_csv_read_workbook($file['tmp_name'], $extension);
            } elseif (in_array($extension, ['csv','tsv'], true)) {
                $stream = fopen($file['tmp_name'], 'rb');
                if (!$stream) { throw new DomainException('The uploaded spreadsheet could not be read.'); }
                try { $raw = assets_csv_read($stream, $extension === 'tsv' ? "\t" : ','); } finally { fclose($stream); }
            } else {
                throw new DomainException('Choose an XLSX, XLS, XLSM, ODS, Gnumeric, XML, SYLK, HTML, CSV or TSV spreadsheet.');
            }
            $_SESSION['assets_csv_upload'] = [
                'raw' => $raw, 'mapping' => assets_csv_detect_mapping($raw['headers']),
                'token' => bin2hex(random_bytes(24)), 'expires' => time() + 1800,
            ];
        } else {
            throw new DomainException('Choose upload, map columns or confirm import.');
        }
    } catch (DomainException $ex) {
        $error = $ex->getMessage();
        if (input('action') === 'import' && isset($_SESSION['assets_csv_preview'], $_SESSION['assets_csv_upload'])
            && assets_csv_session_valid($_SESSION['assets_csv_preview'], $_SESSION['assets_csv_preview']['token'])) {
            $preview = assets_csv_preview($_SESSION['assets_csv_preview']['rows']);
        }
    }
}
page(['title' => 'Import inventory CSV', 'back' => url('assets/types'), 'menu' => 'types']);
?>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<div class="card mb-3"><div class="card-body">
    <h2 class="card-title">Create products from CSV</h2>
    <p id="csv-help">Upload XLSX, XLSM, XLS, ODS, Gnumeric, SpreadsheetML XML, SYLK, HTML, CSV or TSV files, up to 2 MB / 1,000 products / 100 columns.
        For workbook files, the first worksheet and its first row are used as the header. XLSX/ODS expanded content is limited to 50 MB. Header example:<br>
        <code>category,category,name,sku,shop_quantity,unit,default_note,description</code></p>
    <p>After uploading, review the suggested mapping for every column. Common aliases such as <code>Product Name</code>,
        <code>Qty</code> and <code>Notes</code> are recognized; unknown columns default to Ignore.
        Two category columns suggest parent category and subcategory (or use <code>category,subcategory</code>).
        Only the <code>name</code> mapping is required, and every product row must have a name.
        Unmapped or blank <code>shop_quantity</code> defaults to zero. Blank optional cells and repeated category values are allowed.
        Missing trailing cells are blank; extra cells are errors. Quoted commas and multiline text are supported.
        Each row creates a new product. Choose its tracking in the preview (default bulk), or map an optional
        <code>tracking</code> column with <code>bulk</code>, <code>serial</code>, <code>untracked</code> or <code>none</code> (case-insensitive).
        Bulk creates one stock record with the quantity, including zero stock. Serial creates one stock unit per item
        (at most <?= number_format(assets_csv_serial_limit()) ?> per row), each with its own tag and barcode.
        Untracked creates no stock record unless a SKU or tag needs an informational record to hold it. Unit is saved as a custom field,
        default_note as stock notes, and SKU as a scannable QR-code alias alongside the generated stock barcode.
        Existing products are never updated; repeated nonempty SKUs are errors, not merges.
        Correct duplicate SKUs or map the SKU column to Ignore if scan aliases are not needed. Product rows are never combined.</p>
    <p>Optional <code>tag</code> supplies a custom stock tag when structured tagging is off.
        With structured tagging on, categories are required and stock tags are generated from numeric category/product tags;
        existing category tags must already be valid.</p>
    <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?><input type="hidden" name="action" value="upload">
        <label class="form-label" for="inventory-csv">Inventory spreadsheet file</label>
        <input class="form-control mb-3" type="file" id="inventory-csv" name="csv" accept=".csv,.tsv,.xlsx,.xls,.xlsm,.xltx,.xltm,.xlt,.ods,.gnumeric,.xml,.slk,.html,.htm,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,application/vnd.oasis.opendocument.spreadsheet" required aria-describedby="csv-help">
        <button class="btn btn-primary" type="submit">Upload and map columns</button>
    </form>
</div></div>
<?php if (isset($_SESSION['assets_csv_upload'])):
    $upload = $_SESSION['assets_csv_upload'];
    $labels = ['category' => 'Category (parent)', 'subcategory' => 'Subcategory', 'name' => 'Product name (required)',
        'sku' => 'SKU scan alias', 'shop_quantity' => 'Shop quantity (blank = 0)', 'unit' => 'Unit',
        'default_note' => 'Default stock note', 'description' => 'Description', 'tag' => 'Custom stock tag', 'tracking' => 'Tracking mode'];
?>
<div class="card mb-3"><div class="card-body">
    <h2 class="card-title">Map CSV columns</h2>
    <p>The first record is the header, not a product. Mappings apply by column number, so repeated or blank headers are distinct.
        Each destination can be selected only once; Ignore can be used for any number of columns.
        Ignored values are not imported or field-validated. Sample values below are from the first three product rows.</p>
    <p>Shop quantity defaults to <strong>0</strong> when ignored, unmapped or blank.
        You can remap without uploading again for 30 minutes after upload. Opening this page afresh clears the upload and mapping.
        Submitting a mapping or a new upload invalidates any previous confirmation.</p>
    <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="map">
        <input type="hidden" name="upload_token" value="<?= e($upload['token']) ?>">
        <div class="table-responsive"><table class="table">
            <caption class="visually-hidden">Column numbers, original headers, sample values and import destinations</caption>
            <thead><tr><th scope="col">Column</th><th scope="col">Original header</th><th scope="col">Sample values</th><th scope="col">Destination</th></tr></thead>
            <tbody><?php foreach ($upload['raw']['headers'] as $i => $header): ?><tr>
                <th scope="row"><?= $i + 1 ?></th><td><?= $header === '' ? '(blank header)' : e($header) ?></td>
                <td><?php foreach (array_slice($upload['raw']['rows'], 0, 3) as $sample):
                    $value = (string) ($sample['cells'][$i] ?? '');
                ?><div><?= $value === '' ? '(blank)' : e(mb_substr($value, 0, 160)) ?></div><?php endforeach; ?></td>
                <td><label class="visually-hidden" for="csv-map-<?= $i ?>">Destination for column <?= $i + 1 ?></label>
                    <select class="form-select" id="csv-map-<?= $i ?>" name="mapping[<?= $i ?>]">
                        <option value=""<?= $upload['mapping'][$i] === '' ? ' selected' : '' ?>>Ignore</option>
                        <?php foreach ($labels as $field => $label): ?><option value="<?= e($field) ?>"<?= $upload['mapping'][$i] === $field ? ' selected' : '' ?>><?= e($label) ?> (<?= e($field) ?>)</option><?php endforeach; ?>
                    </select>
                </td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
        <button class="btn btn-primary" type="submit">Validate mapping and preview</button>
    </form>
</div></div>
<?php endif; ?>
<?php if ($preview !== null):
    $validCount = count(array_filter($preview, fn ($row) => !$row['errors']));
    $invalidCount = count($preview) - $validCount;
    $canImport = $validCount && isset($_SESSION['assets_csv_preview']);
?>
<div class="card"><div class="card-body">
    <h2 class="card-title">Preview: <?= $validCount ?> valid, <?= $invalidCount ?> invalid rows</h2>
    <p>No inventory has been written. Remap columns above, correct invalid rows in your CSV and upload again, or explicitly skip them below.</p>
    <div class="table-responsive"><table class="table">
        <caption class="visually-hidden">CSV rows and validation errors</caption>
        <thead><tr><th scope="col">CSV row</th><th scope="col">Category</th><th scope="col">Product</th><th scope="col">SKU</th><th scope="col">Stock</th><th scope="col">Tracking</th><th scope="col">Result</th></tr></thead>
        <tbody><?php foreach ($preview as $i => $row): ?><tr>
            <th scope="row"><?= (int) $row['row'] ?></th>
            <td><?= e(implode(' / ', array_filter([$row['category'], $row['subcategory']], fn ($s) => $s !== ''))) ?></td>
            <td><?= e($row['name']) ?></td><td><?= e($row['sku']) ?></td><td><?= e($row['shop_quantity']) ?> <?= e($row['unit']) ?></td>
            <td><?php if (!$canImport): ?><?= e(assets_csv_tracking_modes()[$row['tracking'] ?? 'bulk'] ?? 'Bulk quantity') ?><?php else: ?><label class="visually-hidden" for="csv-tracking-<?= (int) $i ?>">Tracking for CSV row <?= (int) $row['row'] ?></label>
                <select class="form-select form-select-sm" id="csv-tracking-<?= (int) $i ?>" name="tracking[<?= (int) $i ?>]" form="csv-import-form" data-csv-tracking>
                    <?php foreach (assets_csv_tracking_modes() as $mode => $label): ?><option value="<?= e($mode) ?>"<?= ($row['tracking'] ?? 'bulk') === $mode ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                </select><?php endif; ?></td>
            <td><?php if ($row['errors']): ?><ul class="mb-0 text-danger"><?php foreach ($row['errors'] as $message): ?><li><?= e($message) ?></li><?php endforeach; ?></ul><?php else: ?>Ready to create<?php endif; ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
    <?php if ($canImport): ?>
    <form method="post" id="csv-import-form">
        <?= csrf_field() ?><input type="hidden" name="action" value="import">
        <div class="row g-2 align-items-end mb-3">
            <div class="col-auto"><label class="form-label" for="csv-tracking-all">Set tracking for all rows</label>
                <select class="form-select" id="csv-tracking-all">
                    <?php foreach (assets_csv_tracking_modes() as $mode => $label): ?><option value="<?= e($mode) ?>"><?= e($label) ?></option><?php endforeach; ?>
                </select></div>
            <div class="col-auto"><button class="btn" type="button" id="csv-tracking-apply">Apply to all rows</button></div>
        </div>
        <input type="hidden" name="preview_token" value="<?= e($_SESSION['assets_csv_preview']['token']) ?>">
        <?php if ($invalidCount): ?><label class="form-check mb-3"><input class="form-check-input" type="checkbox" name="skip_invalid" value="1" required><span class="form-check-label">Import only <?= $validCount ?> valid rows; skip all <?= $invalidCount ?> invalid rows.</span></label><?php endif; ?>
        <button type="submit" class="btn btn-primary">Confirm import of <?= $validCount ?> products</button>
    </form>
    <script nonce="<?= e(csp_nonce()) ?>">
    document.getElementById('csv-tracking-apply').addEventListener('click', function () {
        var mode = document.getElementById('csv-tracking-all').value;
        document.querySelectorAll('[data-csv-tracking]').forEach(function (select) { select.value = mode; });
    });
    </script>
    <?php endif; ?>
</div></div>
<?php endif; ?>
