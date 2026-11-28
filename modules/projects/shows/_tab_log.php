<?php
/** @var int $pid */
defined('APP_ROOT') || exit;

$log = projects_audit($pid, 200);
if (!can('projects.finance')) {
    $log = array_values(array_filter($log, fn ($entry) => !str_starts_with($entry['action'], 'project.payment_')));
    foreach ($log as &$entry) {
        $details = json_decode($entry['details'] ?? '', true);
        $entry['details'] = is_array($details) ? json_encode(projects_order_redact_values($details)) : null;
    }
    unset($entry);
}
?>
<div class="card-body">
    <?php if (!$log): ?>
        <?= empty_state('Nothing logged yet', 'Every change to this project is recorded here.', 'history') ?>
    <?php else: ?>
        <ul class="timeline timeline-simple">
            <?php foreach ($log as $a): [$label, $ic, $col] = projects_audit_meta($a['action']); $details = projects_audit_details($a['details']); ?>
                <li class="timeline-event">
                    <div class="timeline-event-icon" style="background:<?= e($col) ?>;color:#fff"><?= icon($ic) ?></div>
                    <div class="card timeline-event-card">
                        <div class="card-body py-2">
                            <div class="text-secondary float-end small" title="<?= e(fmt_date($a['created_at'], true)) ?>"><?= e(time_ago($a['created_at'])) ?></div>
                            <div><strong><?= e(full_name($a) ?: 'System') ?></strong> <?= e(lcfirst($label)) ?></div>
                            <?php if ($details !== ''): ?><div class="small text-secondary"><?= e($details) ?></div><?php endif; ?>
                        </div>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
