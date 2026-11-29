<?php
defined('APP_ROOT') || exit;
require_perm('operations.view');
require_perm('reports.view');
require_perm('reports.export');
require_once APP_ROOT . '/modules/projects/shows/_order.php';
$session = DB::one('SELECT s.* FROM project_operation_sessions s JOIN projects p ON p.id=s.project_id WHERE s.id=? AND p.deleted_at IS NULL',[route_id()]) ?? abort(404);
$receipt = projects_order_public_receipt(json_decode($session['receipt_json'],true,32,JSON_THROW_ON_ERROR));
page(['title'=>'Partial operation receipt #'.$session['id'],'pretitle'=>$receipt['show_name']]);
?>
<style>
@media print { .navbar, .page-header, .footer, .receipt-tools { display:none !important; } .card { border:0; } }
</style>
<div class="receipt-tools btn-list mb-3"><button class="btn btn-primary" type="button" id="printSessionReceipt">Print / save as PDF</button><a class="btn" href="<?= e(url('operations/'.$receipt['operation'],['show_id'=>$receipt['project_id']])) ?>">Continue show operations</a></div>
<div class="card"><div class="card-body">
    <h2><?= e($receipt['show_name']) ?> — <?= e(projects_operation_labels()[$receipt['operation']]) ?> session #<?= (int)$session['id'] ?></h2>
    <p><?= e($receipt['at']) ?> · Operator #<?= (int)$receipt['actor_id'] ?></p>
    <p><?= e($receipt['note']) ?></p>
    <h3>Products processed in this session</h3>
    <table class="table"><thead><tr><th>Category / subcategory</th><th>Product</th><th>Quantity this session</th><th>Stock tags</th></tr></thead><tbody>
    <?php foreach ($receipt['lines'] as $line): ?><tr><td><?= e($line['category']) ?></td><td><?= e($line['product']) ?></td><td><?= (int)$line['quantity'] ?></td><td><?= e(implode(', ',array_unique($line['tags']))) ?></td></tr><?php endforeach; ?>
    <?php if (!$receipt['lines']): ?><tr><td colspan="4">No products scanned in this session.</td></tr><?php endif; ?>
    </tbody></table>
    <h3>Show progress at finish (not a completion certificate)</h3>
    <table class="table"><thead><tr><th>Product</th><th>Order total</th><?php foreach ($receipt['steps'] as $step): ?><th><?= e(projects_operation_labels()[$step]) ?></th><?php endforeach; ?></tr></thead><tbody>
    <?php foreach ($receipt['progress'] as $product): ?><tr><td><?= e($product['category'].' · '.$product['name']) ?></td><td><?= (int)$product['expected'] ?></td><?php foreach ($receipt['steps'] as $step): ?><td><?= (int)$product['state'][projects_operation_field($step)] ?></td><?php endforeach; ?></tr><?php endforeach; ?>
    </tbody></table>
</div></div>
<script nonce="<?= e(csp_nonce()) ?>">document.getElementById('printSessionReceipt').addEventListener('click',()=>window.print());</script>
