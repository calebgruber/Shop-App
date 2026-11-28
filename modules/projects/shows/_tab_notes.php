<?php
/** @var array $project @var int $pid @var string $here @var bool $canEdit */
defined('APP_ROOT') || exit;

$notes = DB::all(
    'SELECT n.*, u.first_name, u.last_name, u.color FROM project_notes n LEFT JOIN users u ON u.id = n.user_id
      WHERE n.project_id = ? ORDER BY n.created_at DESC, n.id DESC',
    [$pid]
);
?>
<div class="card-body">
    <div class="row g-4">
        <div class="col-lg-<?= $canEdit ? '7' : '12' ?>">
            <?php if (!$notes): ?>
                <?= empty_state('No notes yet', 'Keep a running log of calls, decisions and reminders for this project.', 'notes') ?>
            <?php else: ?>
                <ul class="timeline">
                    <?php foreach ($notes as $n): ?>
                        <li class="timeline-event">
                            <div class="timeline-event-icon" style="background:<?= e(hex_color($n['color'], '#066fd1')) ?>;color:#fff"><?= icon('note') ?></div>
                            <div class="card timeline-event-card">
                                <div class="card-body">
                                    <div class="d-flex align-items-start">
                                        <div class="flex-fill">
                                            <h4 class="mb-1"><?= e($n['title']) ?></h4>
                                            <div class="text-secondary small mb-2">
                                                <?= e(full_name($n) ?: 'Unknown user') ?> · <span title="<?= e(fmt_date($n['created_at'], true)) ?>"><?= e(time_ago($n['created_at'])) ?></span>
                                            </div>
                                        </div>
                                        <?php if ($canEdit || (int) $n['user_id'] === auth_id()): ?>
                                            <?= post_button($here, '', 'trash', 'btn-sm btn-icon btn-ghost-danger', ['action' => 'note_delete', 'note_id' => $n['id'], 'tab' => 'notes'], 'Delete this note?') ?>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($n['body']): ?><div><?= nl2br_e($n['body']) ?></div><?php endif; ?>
                                </div>
                            </div>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
        <?php if ($canEdit): ?>
            <div class="col-lg-5">
                <div class="card card-sm">
                    <div class="card-header"><h3 class="card-title"><?= icon('pencil-plus', 'me-2') ?>Add note</h3></div>
                    <form method="post" action="<?= e($here) ?>" class="card-body">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="note_add">
                        <input type="hidden" name="tab" value="notes">
                        <?= form_input('title', 'Title', '', ['maxlength' => 190, 'placeholder' => 'e.g. ' . ProductionContact::label() . ' call']) ?>
                        <?= form_textarea('body', 'Note', '', ['rows' => 5]) ?>
                        <button type="submit" class="btn btn-primary w-100"><?= icon('device-floppy') ?> Save note</button>
                    </form>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>
