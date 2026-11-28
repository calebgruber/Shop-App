<?php
defined('APP_ROOT') || exit;
$legacyLines = DB::all(
    'SELECT pa.*,a.tag,a.serial,t.name AS type_name,s.name AS assignment_status
       FROM project_assets pa JOIN assets a ON a.id=pa.asset_id JOIN asset_types t ON t.id=a.asset_type_id
       LEFT JOIN assignment_statuses s ON s.id=pa.assignment_status_id
      WHERE pa.project_id=? AND pa.prepared_quantity=0 AND pa.picked_quantity=0 AND pa.dispatched_quantity=0 AND pa.returned_quantity=0 AND pa.qc_quantity=0
        AND NOT EXISTS (SELECT 1 FROM project_asset_operations o WHERE o.project_id=pa.project_id AND o.asset_id=pa.asset_id)
      ORDER BY t.name,a.tag', [$pid]
);
if (!$legacyLines) {
    return;
}
$legacyStatuses = $canOrder ? options_lookup('assignment_statuses') : [];
$legacyPrices = $project['uses_finance'] && can('projects.finance');
$legacyHere = url('projects/shows/'.$pid);
?>
<div class="card-body border-top" id="legacy-allocations">
    <h3>Legacy unprepared allocations</h3>
    <p class="text-secondary">These existing allocations still reserve stock, including after an initial order is created. Removing an allocation releases its stock reservation<?= values_enabled() ? ' and can reduce historical hire charges' : '' ?>; it is not an order migration. Scanned allocations are retained and cannot be edited or removed here.</p>
    <div class="table-responsive"><table class="table table-vcenter">
        <thead><tr><th>Asset</th><th>Quantity</th><th>Status</th><th>Comment<?= $legacyPrices ? ' / price' : '' ?></th><?php if ($canOrder): ?><th>Remove</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($legacyLines as $legacy): ?>
            <tr>
                <td><?= e($legacy['tag']) ?> · <?= e($legacy['type_name']) ?><?php if ($legacy['serial']): ?><div class="small text-secondary">S/N <?= e($legacy['serial']) ?></div><?php endif; ?></td>
                <td><?= (int)$legacy['quantity'] ?></td>
                <td>
                    <?php if ($canOrder): ?>
                        <form method="post" action="<?= e($legacyHere) ?>" data-no-loader>
                            <?= csrf_field() ?><input type="hidden" name="action" value="asset_status"><input type="hidden" name="line_id" value="<?= (int)$legacy['id'] ?>"><input type="hidden" name="tab" value="order">
                            <select class="form-select form-select-sm" name="assignment_status_id" aria-label="Status for <?= e($legacy['tag']) ?>" data-submit-on-change="1">
                                <option value="">— No status —</option><?php foreach ($legacyStatuses as $id=>$option): ?><option value="<?= (int)$id ?>" <?= (int)$legacy['assignment_status_id']===(int)$id ? 'selected' : '' ?>><?= e($option['label']) ?></option><?php endforeach; ?>
                            </select>
                        </form>
                    <?php else: ?><?= e($legacy['assignment_status'] ?: '—') ?><?php endif; ?>
                </td>
                <td>
                    <?php if ($canOrder): ?>
                        <form method="post" action="<?= e($legacyHere) ?>" class="d-flex flex-wrap gap-2">
                            <?= csrf_field() ?><input type="hidden" name="action" value="asset_update"><input type="hidden" name="line_id" value="<?= (int)$legacy['id'] ?>"><input type="hidden" name="tab" value="order">
                            <input class="form-control form-control-sm w-auto" name="comment" maxlength="255" value="<?= e($legacy['comment']) ?>" aria-label="Comment for <?= e($legacy['tag']) ?>" placeholder="Comment">
                            <?php if ($legacyPrices): ?>
                                <input class="form-control form-control-sm w-auto" type="number" step="0.01" min="0" name="custom_price" value="<?= e($legacy['custom_price']) ?>" aria-label="Custom price for <?= e($legacy['tag']) ?>" placeholder="Custom price">
                                <input class="form-control form-control-sm w-auto" type="number" step="0.01" min="0" max="100" name="discount_pct" value="<?= e($legacy['discount_pct']) ?>" aria-label="Discount percent for <?= e($legacy['tag']) ?>">
                            <?php endif; ?>
                            <button class="btn btn-sm" type="submit">Save</button>
                        </form>
                    <?php else: ?><?= e($legacy['comment'] ?: '—') ?><?php endif; ?>
                </td>
                <?php if ($canOrder): ?><td><?= post_button($legacyHere, 'Remove', 'trash', 'btn-sm btn-outline-danger', ['action'=>'asset_remove','line_id'=>$legacy['id'],'tab'=>'order'], 'Remove this unprepared legacy allocation? This releases its stock reservation' . (values_enabled() ? ' and can reduce historical hire charges' : '') . '. This does not migrate it to the order.') ?></td><?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
