<?php
/** Additional dates tab. @var array $extraDates @var int $pid @var string $here @var bool $canEdit */
defined('APP_ROOT') || exit;

$editing = null;
if ($canEdit && ($editId = (int) query('edit', 0)) > 0) {
    foreach ($extraDates as $d) {
        if ((int) $d['id'] === $editId) {
            $editing = $d;
        }
    }
}
$dateValue = static function (?string $value, bool $allDay): string {
    return $value === null ? '' : ($allDay ? substr($value, 0, 10) : $value);
};
$editAllDay = $editing ? projects_date_all_day($editing['start_at'], $editing['end_at']) : false;
$tabUrl = url('projects/shows/' . $pid, ['tab' => 'dates']);
?>
<div class="card-body" id="show-dates">
    <div class="row g-4">
        <div class="col-lg-<?= $canEdit ? '7' : '12' ?>">
            <?php if (!$extraDates): ?>
                <?= empty_state('No additional dates', 'Add load-in, rehearsal or pickup dates to show them on the calendar.', 'calendar-plus') ?>
            <?php else: ?>
                <div class="list-group">
                    <?php foreach ($extraDates as $d): ?>
                        <div class="list-group-item<?= $editing && (int) $editing['id'] === (int) $d['id'] ? ' bg-primary-lt' : '' ?>">
                            <div class="row align-items-center g-2">
                                <div class="col-auto"><span class="badge bg-blue-lt"><?= e($d['label']) ?></span></div>
                                <div class="col">
                                    <div class="fw-medium"><?= e(projects_date_span($d['start_at'], $d['end_at'])) ?></div>
                                    <?php if ($d['notes'] !== null && $d['notes'] !== ''): ?><div class="small text-secondary"><?= e($d['notes']) ?></div><?php endif; ?>
                                </div>
                                <?php if ($canEdit): ?>
                                    <div class="col-auto d-print-none d-flex gap-1">
                                        <a href="<?= e(url('projects/shows/' . $pid, ['tab' => 'dates', 'edit' => (int) $d['id']])) ?>" class="btn btn-sm btn-ghost-secondary"><?= icon('edit') ?> Edit</a>
                                        <?= post_button($here, 'Remove', 'trash', 'btn-sm btn-ghost-danger', ['action' => 'date_delete', 'date_id' => (string) $d['id']], 'Remove this date?') ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($canEdit): ?>
            <div class="col-lg-5 d-print-none">
                <form method="post" action="<?= e($here) ?>" class="card card-sm" id="show-date-form">
                    <div class="card-header"><h3 class="card-title"><?= icon($editing ? 'edit' : 'calendar-plus', 'me-2') ?><?= $editing ? 'Edit date' : 'Add date' ?></h3></div>
                    <div class="card-body">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="<?= $editing ? 'date_update' : 'date_add' ?>">
                        <?php if ($editing): ?><input type="hidden" name="date_id" value="<?= (int) $editing['id'] ?>"><?php endif; ?>
                        <?= form_input('pd_label', 'Label', $editing['label'] ?? '', ['required' => true, 'maxlength' => 100, 'placeholder' => 'Load-in, Rehearsal, Pickup…']) ?>
                        <?= form_datetime('pd_start', 'Start', $dateValue($editing['start_at'] ?? null, $editAllDay), ['required' => true, 'hint' => 'Leave the time empty for all day.']) ?>
                        <?= form_datetime('pd_end', 'End', $dateValue($editing['end_at'] ?? null, $editAllDay), ['hint' => 'Optional; defaults to the start day.']) ?>
                        <?= form_input('pd_notes', 'Note', $editing['notes'] ?? '', ['maxlength' => 500]) ?>
                    </div>
                    <div class="card-footer d-flex gap-2 justify-content-end">
                        <?php if ($editing): ?><a href="<?= e($tabUrl) ?>" class="btn btn-link">Cancel</a><?php endif; ?>
                        <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> <?= $editing ? 'Save changes' : 'Save date' ?></button>
                    </div>
                </form>
            </div>
        <?php endif; ?>
    </div>
</div>
