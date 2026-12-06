<?php
/** @var array $project @var int $pid */
defined('APP_ROOT') || exit;

$lines = project_asset_lines($project);
$canAssets = can('projects.assets');
$showPrices = $project['uses_finance'] && can('projects.finance');
$assignOpts = options_lookup('assignment_statuses');
$here = url('projects/shows/' . $pid);
$groups = [];
$total = 0.0;
$mass = 0.0;
foreach ($lines as $l) {
    $groups[$l['category_name'] ?? 'Uncategorised'][] = $l;
    $total += $l['line_price'];
    $mass += (float) $l['eff_mass_kg'] * (int)$l['quantity'];
}
// clash / maintenance warnings per line
$warn = [];
foreach ($lines as $l) {
    $w = [];
    if (empty($project['assets_released'])) {
        foreach (asset_clashes((int) $l['asset_id'], $project['start_at'], $project['end_at'], $pid) as $c) {
            $w[] = ['calendar-x', '#d63939', 'Also on “' . $c['name'] . '” (' . projects_date_range($c['start_at'], $c['end_at']) . ')', url('projects/shows/' . $c['id'])];
        }
    }
    foreach (asset_open_jobs((int) $l['asset_id']) as $j) {
        $w[] = ['tool', $j['block_assets'] ? '#d63939' : '#f59f00', 'Maintenance: ' . $j['title'] . ' (' . ($j['status'] ?? 'open') . ')', url('maintenance/jobs/' . $j['id'])];
    }
    if ($w) {
        $warn[$l['id']] = $w;
    }
}
$days = hire_days($project['start_at'], $project['end_at']);
?>
<?php if ($canAssets): ?>
    <div class="card-body border-bottom d-print-none">
        <form method="post" action="<?= e($here) ?>" class="row g-2 align-items-end">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="assets_add">
            <input type="hidden" name="tab" value="assets">
            <div class="col-lg-6">
                <?= form_select('asset_ids', 'Add assets', [], null, [
                    'multiple' => true, 'remote' => url('search', ['format' => 'json', 'type' => 'assets']),
                    'placeholder' => 'Search by tag, serial or name…', 'wrap_class' => 'mb-0',
                ]) ?>
            </div>
            <div class="col-lg-4">
                <?= form_input('tags', 'or scan / type tags', '', ['icon' => 'barcode', 'placeholder' => 'A-0001, A-0002 …', 'wrap_class' => 'mb-0', 'maxlength' => 5000]) ?>
            </div>
            <div class="col-lg-2">
                <button type="submit" class="btn btn-primary w-100"><?= icon('package-import') ?> Add</button>
            </div>
        </form>
    </div>
<?php endif; ?>

<?php if (!$lines): ?>
    <div class="card-body"><?= empty_state('No assets yet', $canAssets ? 'Search above or scan barcodes to add kit to this project.' : 'Kit added to this project will be listed here.', 'packages') ?></div>
<?php else: ?>
    <div class="card-body border-bottom d-print-none">
        <div class="d-flex flex-wrap align-items-center gap-3">
            <div><span class="text-secondary">Assets</span> <strong><?= count($lines) ?></strong></div>
            <div><span class="text-secondary">Weight</span> <strong><?= e(number_format($mass, 1)) ?> kg</strong></div>
            <div><span class="text-secondary">Hire days</span> <strong><?= $days ?></strong></div>
            <?php if ($showPrices): ?><div><span class="text-secondary">Hire total</span> <strong><?= e(money($total)) ?></strong></div><?php endif; ?>
            <?php if ($warn): ?><div><?= badge(count($warn) . ' warning' . (count($warn) === 1 ? '' : 's'), '#d63939') ?></div><?php endif; ?>
            <div class="ms-auto btn-list">
                <input type="search" class="form-control form-control-sm d-inline-block w-auto" placeholder="Filter list…" data-filter="#assetLines tbody tr[data-line]">
                <a class="btn btn-sm" href="<?= e(url('projects/shows/'.$pid, ['pick_list' => 1])) ?>"><?= icon('printer') ?> Print pick list</a>
            </div>
        </div>
        <?php if ($canAssets): ?>
            <form method="post" action="<?= e($here) ?>" id="bulkAssets" class="d-flex flex-wrap align-items-center gap-2 mt-3">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="assets_bulk">
                <input type="hidden" name="tab" value="assets">
                <span class="text-secondary small">With selected:</span>
                <div style="min-width:14rem">
                    <select name="assignment_status_id" class="form-select form-select-sm" aria-label="Assignment status">
                        <option value="">— No status —</option>
                        <?php foreach ($assignOpts as $v => $o): ?>
                            <option value="<?= (int) $v ?>" data-color="<?= e(hex_color($o['color'])) ?>"><?= e($o['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="submit" name="bulk" value="status" class="btn btn-sm"><?= icon('checks') ?> Set status</button>
                <button type="submit" name="bulk" value="remove" class="btn btn-sm btn-outline-danger" formnovalidate><?= icon('trash') ?> Remove</button>
            </form>
        <?php endif; ?>
    </div>

    <div class="table-responsive d-print-none">
        <table class="table table-vcenter card-table" id="assetLines">
            <thead><tr>
                <?php if ($canAssets): ?><th class="w-1"><input class="form-check-input m-0 align-middle" type="checkbox" data-check-all="bulkAssets" aria-label="Select all"></th><?php endif; ?>
                <th>Asset</th>
                <th>Assignment status</th>
                <?php if ($showPrices): ?><th class="text-end">Price</th><?php endif; ?>
                <th>Comment</th>
                <th class="w-1"></th>
            </tr></thead>
            <tbody>
            <?php foreach ($groups as $cat => $rows): $first = $rows[0]; ?>
                <tr class="bg-body-tertiary">
                    <td colspan="<?= 4 + ($canAssets ? 1 : 0) + ($showPrices ? 1 : 0) ?>" class="py-2">
                        <span class="avatar avatar-xs me-2" style="background:<?= e(hex_color($first['category_color'], '#868e96')) ?>22;color:<?= e(hex_color($first['category_color'], '#868e96')) ?>"><?= icon($first['category_icon'] ?: 'box') ?></span>
                        <strong><?= e($cat) ?></strong> <span class="text-secondary ms-1"><?= count($rows) ?></span>
                    </td>
                </tr>
                <?php foreach ($rows as $l): ?>
                    <tr data-line="<?= (int) $l['id'] ?>">
                        <?php if ($canAssets): ?><td><input class="form-check-input m-0 align-middle" type="checkbox" name="line_ids[]" value="<?= (int) $l['id'] ?>" form="bulkAssets" aria-label="Select"></td><?php endif; ?>
                        <td>
                            <div class="d-flex align-items-center">
                                <div>
                                    <a href="<?= e(url('assets/items/' . $l['asset_id'])) ?>" class="fw-medium text-reset"><?= e($l['tag']) ?></a>
                                    <span class="text-secondary ms-1"><?= e($l['type_name']) ?></span>
                                    <?php if ($l['serial']): ?><div class="small text-secondary">S/N <?= e($l['serial']) ?></div><?php endif; ?>
                                    <div class="small text-secondary">Allocated <?= (int)$l['quantity'] ?> · Prepared <?= (int)$l['prepared_quantity'] ?> · Picked <?= (int)$l['picked_quantity'] ?> · Dispatched <?= (int)$l['dispatched_quantity'] ?> · Returned <?= (int)$l['returned_quantity'] ?> · QC <?= (int)$l['qc_quantity'] ?></div>
                                </div>
                                <?php foreach ($warn[$l['id']] ?? [] as [$wi, $wc, $wt, $wu]): ?>
                                    <a href="<?= e($wu) ?>" class="ms-2" style="color:<?= e($wc) ?>" title="<?= e($wt) ?>" data-bs-toggle="tooltip"><?= icon($wi) ?></a>
                                <?php endforeach; ?>
                            </div>
                        </td>
                        <td style="min-width:12rem">
                            <?php if ($canAssets): ?>
                                <form method="post" action="<?= e($here) ?>" data-no-loader>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="asset_status">
                                    <input type="hidden" name="tab" value="assets">
                                    <input type="hidden" name="line_id" value="<?= (int) $l['id'] ?>">
                                    <select name="assignment_status_id" class="form-select form-select-sm" data-submit-on-change="1" aria-label="Assignment status">
                                        <option value="">— No status —</option>
                                        <?php foreach ($assignOpts as $v => $o): ?>
                                            <option value="<?= (int) $v ?>" data-color="<?= e(hex_color($o['color'])) ?>" <?= (int) $l['assignment_status_id'] === (int) $v ? 'selected' : '' ?>><?= e($o['label']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </form>
                            <?php else: ?>
                                <?= $l['assignment_status'] ? badge($l['assignment_status'], $l['assignment_color']) : '—' ?>
                            <?php endif; ?>
                        </td>
                        <?php if ($showPrices): ?>
                            <td class="text-end text-nowrap">
                                <?= e(money($l['line_price'])) ?>
                                <?php if ($l['custom_price'] !== null): ?><div class="small text-secondary">custom</div><?php endif; ?>
                                <?php if ((float) $l['discount_pct'] > 0): ?><div class="small text-success">-<?= e(rtrim(rtrim((string) $l['discount_pct'], '0'), '.')) ?>%</div><?php endif; ?>
                            </td>
                        <?php endif; ?>
                        <td class="text-secondary small"><?= e($l['comment']) ?></td>
                        <td class="text-nowrap">
                            <?php if ($canAssets): ?>
                                <button type="button" class="btn btn-sm btn-icon btn-ghost-primary" title="<?= $showPrices ? 'Edit price / comment' : 'Edit comment' ?>"
                                    <?= projects_fill_attrs('#lineModal', [
                                        'line_id' => (int) $l['id'],
                                        ...($showPrices ? ['custom_price' => $l['custom_price'], 'discount_pct' => (float) $l['discount_pct']] : []),
                                        'comment' => (string) $l['comment'],
                                    ], 'Edit ' . $l['tag'] . ' – ' . $l['type_name']) ?>><?= icon('edit') ?></button>
                                <?= post_button($here, '', 'x', 'btn-sm btn-icon btn-ghost-danger', ['action' => 'asset_remove', 'line_id' => $l['id'], 'tab' => 'assets'], 'Remove ' . $l['tag'] . ' from this project?') ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
            <?php if ($showPrices): ?>
                <tfoot><tr>
                    <td colspan="<?= 2 + ($canAssets ? 1 : 0) ?>" class="text-end fw-bold">Hire total (<?= $days ?> day<?= $days === 1 ? '' : 's' ?>)</td>
                    <td class="text-end fw-bold"><?= e(money($total)) ?></td>
                    <td colspan="2"></td>
                </tr></tfoot>
            <?php endif; ?>
        </table>
    </div>

    <!-- Print-only pick list -->
    <div class="d-none d-print-block p-3">
        <h2 class="mb-1">Pick list – <?= e($project['name']) ?></h2>
        <div class="text-secondary mb-3">
            <?= e(projects_date_range($project['start_at'], $project['end_at'], true)) ?>
            <?= $project['location_name'] ? ' · ' . e($project['location_name']) : '' ?>
            <?= $project['client_name'] ? ' · ' . e($project['client_name']) : '' ?>
            · <?= count($lines) ?> items · <?= e(number_format($mass, 1)) ?> kg
            <?php if ($project['deliver_at']): ?><br>Deliver: <?= e(fmt_date($project['deliver_at'], true)) ?><?php endif; ?>
            <?php if ($project['return_at']): ?> · Return: <?= e(fmt_date($project['return_at'], true)) ?><?php endif; ?>
        </div>
        <table class="table table-sm table-bordered">
            <thead><tr><th style="width:2rem">Out</th><th style="width:2rem">In</th><th>Tag</th><th>Item</th><th>Serial</th><th>Comment</th></tr></thead>
            <tbody>
            <?php foreach ($groups as $cat => $rows): ?>
                <tr><th colspan="6"><?= e($cat) ?> (<?= count($rows) ?>)</th></tr>
                <?php foreach ($rows as $l): ?>
                    <tr><td>☐</td><td>☐</td><td><?= e($l['tag']) ?></td><td><?= e($l['type_name']) ?> × <?= (int)$l['quantity'] ?></td><td><?= e($l['serial']) ?></td><td><?= e($l['comment']) ?></td></tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php if ($project['delivery_notes']): ?><p><strong>Delivery notes:</strong> <?= nl2br_e($project['delivery_notes']) ?></p><?php endif; ?>
        <p class="mt-4">Picked by: ____________________ &nbsp; Checked by: ____________________</p>
    </div>

    <?php if ($canAssets): ?>
        <div class="modal modal-blur fade" id="lineModal" tabindex="-1" aria-hidden="true" data-fill-modal>
            <div class="modal-dialog modal-dialog-centered">
                <form method="post" action="<?= e($here) ?>" class="modal-content">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="asset_update">
                    <input type="hidden" name="tab" value="assets">
                    <input type="hidden" name="line_id" value="<?= e(old('line_id', '')) ?>">
                    <div class="modal-header"><h5 class="modal-title" data-fill-title>Edit asset line</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                    <div class="modal-body">
                        <div class="row">
                            <div class="col-6"><?= form_money('custom_price', 'Custom price', '', ['hint' => 'Blank = calculated from rates', 'min' => null]) ?></div>
                            <div class="col-6"><?= form_input('discount_pct', 'Discount', '0', ['type' => 'number', 'step' => '0.01', 'min' => '0', 'max' => '100', 'suffix' => '%']) ?></div>
                        </div>
                        <?= form_input('comment', 'Comment', '', ['maxlength' => 255, 'placeholder' => 'e.g. Spare lamp included']) ?>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-link" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save</button>
                    </div>
                </form>
            </div>
        </div>
        <script nonce="<?= e(csp_nonce()) ?>">
            document.addEventListener('change', function (e) {
                var all = e.target.closest('[data-check-all]');
                if (!all) { return; }
                document.querySelectorAll('input[type=checkbox][form="' + all.getAttribute('data-check-all') + '"]').forEach(function (c) {
                    if (!c.closest('tr').classList.contains('d-none')) { c.checked = all.checked; }
                });
            });
        </script>
    <?php endif; ?>
<?php endif; ?>
