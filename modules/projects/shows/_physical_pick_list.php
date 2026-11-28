<?php
defined('APP_ROOT') || exit;
$physicalLines = project_asset_lines($project);
$physicalGroups = [];
$physicalMass = 0.0;
foreach ($physicalLines as $line) {
    $physicalGroups[$line['category_name'] ?? 'Uncategorised'][] = $line;
    $physicalMass += (float)$line['eff_mass_kg'] * (int)$line['quantity'];
}
page([
    'title'=>'Physical pick list – '.$project['name'],
    'back'=>url('projects/shows/'.$pid,['tab'=>'order']),
    'menu'=>'shows',
]);
?>
<div class="card">
    <div class="card-body">
        <div class="d-print-none mb-3"><button class="btn btn-primary" type="button" data-print>Print pick list</button></div>
        <h2>Physical pick list – <?= e($project['name']) ?></h2>
        <p class="text-secondary"><?= e(projects_date_range($project['start_at'],$project['end_at'],true)) ?>
            <?= $project['location_name'] ? ' · '.e($project['location_name']) : '' ?>
            <?= $project['client_name'] ? ' · '.e($project['client_name']) : '' ?>
            · <?= count($physicalLines) ?> items · <?= e(number_format($physicalMass,1)) ?> kg
            <?php if ($project['deliver_at']): ?><br>Deliver: <?= e(fmt_date($project['deliver_at'],true)) ?><?php endif; ?>
            <?php if ($project['return_at']): ?> · Return: <?= e(fmt_date($project['return_at'],true)) ?><?php endif; ?>
        </p>
        <p class="d-print-none text-secondary">This list shows physical allocations, not the order revision or unprepared product demand.</p>
        <div class="table-responsive"><table class="table table-sm table-bordered">
            <thead><tr><th>Out</th><th>In</th><th>Tag</th><th>Item</th><th>Serial</th><th>Comment</th></tr></thead>
            <tbody>
            <?php foreach ($physicalGroups as $category=>$rows): ?>
                <tr><th colspan="6"><?= e($category) ?> (<?= count($rows) ?>)</th></tr>
                <?php foreach ($rows as $line): ?>
                    <tr><td>☐</td><td>☐</td><td><?= e($line['tag']) ?></td><td><?= e($line['type_name']) ?> × <?= (int)$line['quantity'] ?></td><td><?= e($line['serial']) ?></td><td><?= e($line['comment']) ?></td></tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            </tbody>
        </table></div>
        <?php if (!$physicalLines): ?><p>No physical allocations.</p><?php endif; ?>
        <?php if ($project['delivery_notes']): ?><p><strong>Delivery notes:</strong> <?= nl2br_e($project['delivery_notes']) ?></p><?php endif; ?>
        <p>Picked by: ____________________ &nbsp; Checked by: ____________________</p>
    </div>
</div>
