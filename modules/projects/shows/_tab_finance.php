<?php
/** @var array $project @var int $pid @var string $here */
defined('APP_ROOT') || exit;

require_perm('projects.finance');
$fin = project_finance($project);
$types = projects_payment_types();
$payments = DB::all(
    'SELECT pp.*, u.first_name, u.last_name, u.color FROM project_payments pp LEFT JOIN users u ON u.id = pp.created_by
      WHERE pp.project_id = ? ORDER BY pp.type, pp.paid_on IS NULL, pp.paid_on, pp.id',
    [$pid]
);
$byType = [];
foreach ($payments as $p) {
    $byType[$p['type']][] = $p;
}
$typeOpts = [];
foreach ($types as $k => $t) {
    $typeOpts[$k] = ['label' => $t['label'], 'icon' => $t['icon'], 'color' => $t['color']];
}
$tabFinance = url('projects/shows/' . $pid, ['tab' => 'finance']);
$physicalFinance = project_asset_lines($project);
?>
<div class="card-body">
    <div class="row row-cards mb-3">
        <div class="col-sm-6 col-xl-3"><?= stat_card('Equipment hire', money($fin['hire']), 'packages', '#066fd1', url('projects/shows/' . $pid, ['tab' => 'order']), hire_days($project['start_at'], $project['end_at']) . ' hire day(s)') ?></div>
        <div class="col-sm-6 col-xl-3"><?= stat_card('Sales', money($fin['sales']), 'shopping-cart', '#ae3ec9') ?></div>
        <div class="col-sm-6 col-xl-3"><?= stat_card('Total charges', money($fin['total']), 'receipt', '#4263eb', '', 'Received ' . money($fin['received'])) ?></div>
        <div class="col-sm-6 col-xl-3"><?= stat_card('Outstanding', money($fin['outstanding']), $fin['outstanding'] > 0 ? 'alert-circle' : 'circle-check', $fin['outstanding'] > 0 ? '#d63939' : '#2fb344') ?></div>
    </div>
    <div class="row g-2 mb-2 text-secondary small">
        <div class="col-auto"><?= icon('truck') ?> Sub-hire charges <strong><?= e(money($fin['subhire'])) ?></strong></div>
        <div class="col-auto"><?= icon('user-dollar') ?> Staff charges <strong><?= e(money($fin['staff'])) ?></strong></div>
        <div class="col-auto"><?= icon('info-circle') ?> Total = hire + sales + sub-hire + staff; outstanding = total − received.</div>
    </div>
</div>

<?php if ($physicalFinance): ?>
    <div class="card-body border-top">
        <h3>Physical allocation pricing</h3>
        <p class="text-secondary small">Read-only allocation prices, including scanned items. The equipment hire total uses these allocations only for a version-zero legacy show; otherwise it uses the product order.</p>
        <div class="table-responsive"><table class="table table-vcenter">
            <thead><tr><th>Asset</th><th>Quantity</th><th>Custom unit price</th><th>Discount</th><th>Allocation hire total</th></tr></thead>
            <tbody><?php foreach ($physicalFinance as $line): ?>
                <tr><td><?= e($line['tag']) ?> · <?= e($line['type_name']) ?></td><td><?= (int)$line['quantity'] ?></td>
                    <td><?= $line['custom_price'] === null ? 'Calculated' : e(money($line['custom_price'])) ?></td>
                    <td><?= e(rtrim(rtrim(number_format((float)$line['discount_pct'],2,'.',''),'0'),'.')) ?>%</td><td><?= e(money($line['line_price'])) ?></td></tr>
            <?php endforeach; ?></tbody>
        </table></div>
    </div>
<?php endif; ?>

<?php if (!$payments): ?>
    <div class="card-body border-top"><?= empty_state('No payments or charges', 'Record money received, sales, sub-hire and staff costs below.', 'coin') ?></div>
<?php else: ?>
    <div class="table-responsive border-top">
        <table class="table table-vcenter card-table">
            <thead><tr><th>Description</th><th>Supplier</th><th class="text-end">Qty</th><th class="text-end">Amount</th><th class="text-end">Line</th><th>Date</th><th class="w-1"></th></tr></thead>
            <tbody>
            <?php foreach ($types as $k => $t): if (empty($byType[$k])) { continue; } $sum = 0.0; ?>
                <tr class="bg-body-tertiary"><td colspan="7" class="py-2">
                    <span style="color:<?= e($t['color']) ?>"><?= icon($t['icon']) ?></span> <strong><?= e($t['label']) ?></strong>
                </td></tr>
                <?php foreach ($byType[$k] as $p): $line = (float) $p['amount'] * (int) $p['quantity']; $sum += $line; ?>
                    <tr>
                        <td>
                            <div><?= e($p['description']) ?></div>
                            <?php if ($p['comment']): ?><div class="small text-secondary"><?= e($p['comment']) ?></div><?php endif; ?>
                        </td>
                        <td class="text-secondary"><?= e($p['supplier'] ?: '—') ?></td>
                        <td class="text-end"><?= (int) $p['quantity'] ?></td>
                        <td class="text-end"><?= e(money($p['amount'])) ?></td>
                        <td class="text-end fw-medium"><?= e(money($line)) ?></td>
                        <td class="text-secondary small text-nowrap"><?= e(fmt_date($p['paid_on'])) ?><?php if ($p['first_name']): ?><div><?= e(full_name($p)) ?></div><?php endif; ?></td>
                        <td><?= post_button($here, '', 'trash', 'btn-sm btn-icon btn-ghost-danger', ['action' => 'payment_delete', 'payment_id' => $p['id'], 'tab' => 'finance'], 'Delete this ' . strtolower($t['label']) . ' line?') ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr><td colspan="4" class="text-end text-secondary">Total <?= e(strtolower($t['label'])) ?></td><td class="text-end fw-bold"><?= e(money($sum)) ?></td><td colspan="2"></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<div class="card-footer">
    <h4 class="mb-3"><?= icon('plus', 'me-1') ?>Add line</h4>
    <form method="post" action="<?= e($here) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="payment_add">
        <input type="hidden" name="tab" value="finance">
        <?= form_selectgroup('type', '', $typeOpts, 'received') ?>
        <div class="row g-2">
            <div class="col-md-4"><?= form_input('description', 'Description', '', ['required' => true, 'placeholder' => 'e.g. Deposit, Gaffer tape, Delivery charge']) ?></div>
            <div class="col-md-3"><?= form_input('supplier', 'Supplier / payer', '', ['maxlength' => 190]) ?></div>
            <div class="col-md-1"><?= form_input('quantity', 'Qty', '1', ['type' => 'number', 'min' => '1', 'max' => '100000']) ?></div>
            <div class="col-md-2"><?= form_money('amount', 'Amount (each)', '', ['required' => true, 'min' => null]) ?></div>
            <div class="col-md-2"><?= form_date('paid_on', 'Date', date('Y-m-d')) ?></div>
        </div>
        <div class="row g-2 align-items-end">
            <div class="col-md-10"><?= form_input('comment', 'Comment', '', ['wrap_class' => 'mb-0']) ?></div>
            <div class="col-md-2"><button type="submit" class="btn btn-primary w-100"><?= icon('device-floppy') ?> Add</button></div>
        </div>
    </form>
</div>
