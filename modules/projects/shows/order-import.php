<?php
defined('APP_ROOT') || exit;
require_perm('projects.view');
require_perm('projects.assets');
require_once __DIR__ . '/../_lib.php';
require_once __DIR__ . '/_order_import.php';

$project = projects_load(route_id()) ?? abort(404);
$pid = (int) $project['id'];
if (!$project['uses_assets']) {
    abort(404);
}
$finance = can('projects.finance');
$uploadKey = 'projects_order_import_upload_' . $pid;
$previewKey = 'projects_order_import_preview_' . $pid;
$back = url('projects/shows/' . $pid, ['tab' => 'order']);

header('Cache-Control: no-store');
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    unset($_SESSION[$uploadKey], $_SESSION[$previewKey]);
}
foreach ([$uploadKey, $previewKey] as $key) {
    if (isset($_SESSION[$key]) && !assets_csv_session_valid($_SESSION[$key], $_SESSION[$key]['token'] ?? null)) {
        unset($_SESSION[$key]);
    }
}

$header = projects_order_header($pid);
$legacyBlock = (int) $header['version'] === 0 && (bool) DB::value('SELECT 1 FROM project_assets WHERE project_id=? LIMIT 1', [$pid]);
$preview = null;
$error = '';
$matchPreview = function (array $rows) use ($project, $finance): array {
    $catalog = projects_order_catalog($project);
    $codes = array_column($rows, 'sku');
    return projects_order_import_match($rows, $catalog, projects_order_import_barcode_index($codes));
};

if (is_post()) {
    if (!csrf_valid()) { abort(419); }
    try {
        if ($legacyBlock) {
            throw new DomainException('This show has legacy allocations. Duplicate it to create a product order before importing.');
        }
        if (input('action') === 'import') {
            $saved = $_SESSION[$previewKey] ?? null;
            $upload = $_SESSION[$uploadKey] ?? null;
            if (!assets_csv_session_valid($saved, input('preview_token'))
                || !assets_csv_session_valid($upload, $saved['upload_token'] ?? null)) {
                throw new DomainException('The preview expired or changed. Map your columns and preview again, or upload the file again.');
            }
            $mode = (string) input('mode');
            if (!in_array($mode, ['replace', 'add'], true)) {
                throw new DomainException('Choose whether imported quantities replace or add to the draft.');
            }
            $preview = $matchPreview($saved['rows']);
            $matched = array_values(array_filter($preview, fn ($row) => $row['status'] === 'matched'));
            if (!$matched) { throw new DomainException('No rows matched a product. Remap the columns or correct the file and upload it again.'); }
            if (count($matched) !== count($preview) && input('skip_unmatched') !== '1') {
                throw new DomainException('Some rows are unmatched, ambiguous or invalid. Correct them, or explicitly choose to import only matched rows.');
            }
            $version = (int) $saved['draft_version'];
            DB::transaction(function () use ($pid) {
                assets_lock_identifiers();
                projects_order_header($pid, true);
            });
            $draft = DB::all('SELECT asset_type_id,required_quantity,spare_quantity,rental_price,notes FROM project_order_lines WHERE project_id=? ORDER BY asset_type_id', [$pid]);
            try {
                $lines = projects_order_import_merge($draft, $matched, $mode, $finance);
                projects_order_save_lines($pid, 'order_save', (string) $version, json_encode($lines, JSON_THROW_ON_ERROR));
            } catch (InvalidArgumentException | JsonException $e) {
                throw new DomainException($e->getMessage());
            } catch (RuntimeException $e) {
                if ($e->getCode() === 409) {
                    throw new DomainException('The draft order changed since this preview (another editor or autosave). Preview again to merge into the latest draft.');
                }
                throw $e;
            }
            audit('project.order_import', 'project', $pid, ['rows' => count($matched), 'mode' => $mode]);
            unset($_SESSION[$previewKey], $_SESSION[$uploadKey]);
            flash('success', count($matched) . ' rows imported into the current draft (' . ($mode === 'add' ? 'added to' : 'replaced') . ' quantities). Save as a new revision when ready.');
            redirect('projects/shows/' . $pid, ['tab' => 'order']);
        } elseif (input('action') === 'map') {
            $saved = $_SESSION[$uploadKey] ?? null;
            if (!assets_csv_session_valid($saved, input('upload_token'))) {
                throw new DomainException('The upload expired or changed. Upload the file again.');
            }
            unset($_SESSION[$previewKey]);
            $mapping = projects_order_import_validate_mapping(input('mapping'), count($saved['raw']['headers']), $finance);
            // Rotate the upload token too, so an older mapping form cannot replace this preview.
            $_SESSION[$uploadKey]['mapping'] = $mapping;
            $_SESSION[$uploadKey]['token'] = bin2hex(random_bytes(24));
            $rows = projects_order_import_map($saved['raw'], $mapping, $finance);
            $preview = $matchPreview($rows);
            $_SESSION[$previewKey] = [
                'rows' => $rows, 'token' => bin2hex(random_bytes(24)), 'expires' => $saved['expires'],
                'upload_token' => $_SESSION[$uploadKey]['token'], 'draft_version' => (int) $header['version'],
            ];
        } elseif (input('action') === 'upload') {
            unset($_SESSION[$previewKey], $_SESSION[$uploadKey]);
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
            $_SESSION[$uploadKey] = [
                'raw' => $raw, 'mapping' => projects_order_import_detect_mapping($raw['headers'], $finance),
                'token' => bin2hex(random_bytes(24)), 'expires' => time() + 1800,
            ];
        } else {
            throw new DomainException('Choose upload, map columns or confirm import.');
        }
    } catch (DomainException $ex) {
        $error = $ex->getMessage();
    }
}
page(['title' => 'Import product order · ' . $project['name'], 'back' => $back, 'menu' => 'shows']);
$labels = projects_order_import_fields($finance);
?>
<?php if ($error !== ''): ?><div class="alert alert-danger" role="alert"><?= e($error) ?></div><?php endif; ?>
<div class="card mb-3"><div class="card-body">
    <h2 class="card-title">Import products into the current draft order</h2>
    <p id="order-csv-help">Upload XLSX, XLSM, XLS, ODS, Gnumeric, SpreadsheetML XML, SYLK, HTML, CSV or TSV files, up to 2 MB / 1,000 rows / 100 columns.
        For workbooks, the first worksheet and its first row (the header) are used. Header example:
        <code>sku,name,category,qty<?= $finance ? ',price' : '' ?>,notes</code></p>
    <p>Rows are matched to products by SKU alias, barcode, stock tag or product code first, then by exact product name
        (narrowed by category, as a full path such as <code>Audio - Speakers</code> or just the subcategory, when names repeat).
        Nothing is written until you confirm. Imports merge into the <strong>current draft</strong>; saved revisions are never changed.
        Products not listed in the file stay on the order unchanged.</p>
    <?php if ($legacyBlock): ?><div class="alert alert-warning mb-0" role="alert">This show has legacy allocations. Duplicate it to create a product order before importing.</div><?php else: ?>
    <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?><input type="hidden" name="action" value="upload">
        <label class="form-label" for="order-csv">Order spreadsheet file</label>
        <input class="form-control mb-3" type="file" id="order-csv" name="csv" accept=".csv,.tsv,.xlsx,.xls,.xlsm,.xltx,.xltm,.xlt,.ods,.gnumeric,.xml,.slk,.html,.htm,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel,application/vnd.oasis.opendocument.spreadsheet" required aria-describedby="order-csv-help">
        <button class="btn btn-primary" type="submit">Upload and map columns</button>
        <a class="btn" href="<?= e($back) ?>">Back to order</a>
    </form>
    <?php endif; ?>
</div></div>
<?php if (isset($_SESSION[$uploadKey])):
    $upload = $_SESSION[$uploadKey];
?>
<div class="card mb-3"><div class="card-body">
    <h2 class="card-title">Map columns</h2>
    <p>The first record is the header. Mappings apply by column number; each destination can be selected once and Ignore any number of times.
        Quantity and either SKU/barcode or product name are required. You can remap for 30 minutes after upload;
        remapping or uploading again invalidates any previous preview.</p>
    <form method="post">
        <?= csrf_field() ?><input type="hidden" name="action" value="map">
        <input type="hidden" name="upload_token" value="<?= e($upload['token']) ?>">
        <div class="table-responsive"><table class="table">
            <caption class="visually-hidden">Column numbers, original headers, sample values and import destinations</caption>
            <thead><tr><th scope="col">Column</th><th scope="col">Original header</th><th scope="col">Sample values</th><th scope="col">Destination</th></tr></thead>
            <tbody><?php foreach ($upload['raw']['headers'] as $i => $headerName): ?><tr>
                <th scope="row"><?= $i + 1 ?></th><td><?= $headerName === '' ? '(blank header)' : e($headerName) ?></td>
                <td><?php foreach (array_slice($upload['raw']['rows'], 0, 3) as $sample):
                    $value = (string) ($sample['cells'][$i] ?? '');
                ?><div><?= $value === '' ? '(blank)' : e(mb_substr($value, 0, 160)) ?></div><?php endforeach; ?></td>
                <td><label class="visually-hidden" for="order-map-<?= $i ?>">Destination for column <?= $i + 1 ?></label>
                    <select class="form-select" id="order-map-<?= $i ?>" name="mapping[<?= $i ?>]">
                        <option value=""<?= $upload['mapping'][$i] === '' ? ' selected' : '' ?>>Ignore</option>
                        <?php foreach ($labels as $field => $label): ?><option value="<?= e($field) ?>"<?= $upload['mapping'][$i] === $field ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
                    </select>
                </td>
            </tr><?php endforeach; ?></tbody>
        </table></div>
        <button class="btn btn-primary" type="submit">Validate mapping and preview</button>
    </form>
</div></div>
<?php endif; ?>
<?php if ($preview !== null):
    $counts = array_count_values(array_column($preview, 'status')) + ['matched' => 0, 'unmatched' => 0, 'ambiguous' => 0, 'invalid' => 0];
    $badges = ['matched' => 'bg-green-lt', 'unmatched' => 'bg-orange-lt', 'ambiguous' => 'bg-yellow-lt', 'invalid' => 'bg-red-lt'];
    $skipped = count($preview) - $counts['matched'];
?>
<div class="card"><div class="card-body">
    <h2 class="card-title">Preview: <?= $counts['matched'] ?> matched, <?= $counts['unmatched'] ?> unmatched, <?= $counts['ambiguous'] ?> ambiguous, <?= $counts['invalid'] ?> invalid</h2>
    <p>No order lines have been written. Repeated rows for the same product are combined.</p>
    <div class="table-responsive"><table class="table">
        <caption class="visually-hidden">Imported rows and how they match products</caption>
        <thead><tr><th scope="col">Row</th><th scope="col">SKU / code</th><th scope="col">Name</th><th scope="col">Category</th><th scope="col">Qty</th><?php if ($finance): ?><th scope="col">Price</th><?php endif; ?><th scope="col">Notes</th><th scope="col">Result</th></tr></thead>
        <tbody><?php foreach ($preview as $row): ?><tr>
            <th scope="row"><?= (int) $row['row'] ?></th>
            <td><?= e($row['sku']) ?></td><td><?= e($row['name']) ?></td><td><?= e($row['category']) ?></td><td><?= e($row['quantity']) ?></td>
            <?php if ($finance): ?><td><?= e($row['price']) ?></td><?php endif; ?>
            <td><?= e(mb_substr($row['notes'], 0, 120)) ?></td>
            <td><span class="badge <?= $badges[$row['status']] ?>"><?= e(ucfirst($row['status'])) ?></span>
                <?php if ($row['status'] === 'matched'): ?><div class="small"><?= e($row['product']) ?> · <?= e($row['product_category'] ?: 'Uncategorised') ?> <span class="text-secondary">(by <?= e($row['match_by']) ?>)</span></div>
                <?php elseif ($row['errors']): ?><ul class="mb-0 text-danger small"><?php foreach ($row['errors'] as $message): ?><li><?= e($message) ?></li><?php endforeach; ?></ul>
                <?php else: ?><div class="small text-secondary"><?= e($row['message']) ?></div><?php endif; ?></td>
        </tr><?php endforeach; ?></tbody>
    </table></div>
    <?php if ($counts['matched'] && isset($_SESSION[$previewKey])): ?>
    <form method="post" class="mt-3">
        <?= csrf_field() ?><input type="hidden" name="action" value="import">
        <input type="hidden" name="preview_token" value="<?= e($_SESSION[$previewKey]['token']) ?>">
        <fieldset class="mb-3"><legend class="form-label">Quantities for products already on the draft</legend>
            <label class="form-check"><input class="form-check-input" type="radio" name="mode" value="replace" checked><span class="form-check-label">Replace the required quantity (and notes, when given) with the imported value</span></label>
            <label class="form-check"><input class="form-check-input" type="radio" name="mode" value="add"><span class="form-check-label">Add imported quantities to the existing required quantity (notes are appended)</span></label>
        </fieldset>
        <?php if ($skipped): ?><label class="form-check mb-3"><input class="form-check-input" type="checkbox" name="skip_unmatched" value="1" required><span class="form-check-label">Import only <?= $counts['matched'] ?> matched rows; skip <?= $skipped ?> unmatched, ambiguous or invalid rows.</span></label><?php endif; ?>
        <button type="submit" class="btn btn-primary">Confirm import into current draft</button>
        <span class="text-secondary small ms-2">Order limits and prepared-stock checks apply, as when saving the draft. The draft must not change before you confirm.</span>
    </form>
    <?php endif; ?>
</div></div>
<?php endif; ?>
