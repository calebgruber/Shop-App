<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_lib.php';

page(['title' => 'Administration']);

$today = date('Y-m-d 00:00:00');
$cards = [];
if (can('admin.users')) {
    $cards[] = stat_card('Active users', (int) DB::value('SELECT COUNT(*) FROM users WHERE deleted_at IS NULL AND is_active = 1'), 'users', '#066fd1', url('admin/users'),
        (int) DB::value('SELECT COUNT(*) FROM users WHERE deleted_at IS NULL AND is_active = 0') . ' inactive');
    $cards[] = stat_card('Logins today', (int) DB::value('SELECT COUNT(*) FROM login_attempts WHERE success = 1 AND created_at >= ?', [$today]), 'login', '#2fb344', url('admin/users'),
        (int) DB::value('SELECT COUNT(*) FROM login_attempts WHERE success = 0 AND created_at >= ?', [$today]) . ' failed attempts');
}
if (can('admin.roles')) {
    $cards[] = stat_card('Roles', (int) DB::value('SELECT COUNT(*) FROM roles'), 'shield-lock', '#ae3ec9', url('admin/roles'));
}
if (can('admin.audit')) {
    $cards[] = stat_card('Audit events today', (int) DB::value('SELECT COUNT(*) FROM audit_log WHERE created_at >= ?', [$today]), 'history', '#f76707', url('admin/audit', ['from' => date('Y-m-d')]));
}

$links = [];
foreach (module_menu('admin') as $m) {
    if (empty($m['permission']) || can($m['permission'])) {
        $links[] = $m;
    }
}
$descriptions = [
    'users'    => 'Invite people, reset passwords, deactivate accounts.',
    'roles'    => 'Group permissions into roles and assign them to users.',
    'settings' => 'Business details, branding, module names and colours.' . (is_admin() ? ' Inventory reset danger zone.' : ''),
    'audit'    => 'Who changed what, and when.',
    'system'   => 'Server health, versions, storage and cache.',
];
$recent = can('admin.audit') ? DB::all(
    'SELECT a.*, u.first_name, u.last_name, u.color FROM audit_log a LEFT JOIN users u ON u.id = a.user_id ORDER BY a.id DESC LIMIT 8'
) : [];
?>
<?php if ($cards): ?>
    <div class="row row-deck row-cards mb-3">
        <?php foreach ($cards as $c): ?><div class="col-sm-6 col-lg-3"><?= $c ?></div><?php endforeach; ?>
    </div>
<?php endif; ?>

<div class="row row-cards">
    <div class="<?= $recent ? 'col-lg-7' : 'col-12' ?>">
        <div class="row row-cards">
            <?php foreach ($links as $m): ?>
                <div class="col-md-6">
                    <a href="<?= e(url('admin/' . $m['path'])) ?>" class="card card-link card-link-pop text-reset text-decoration-none h-100">
                        <div class="card-body d-flex align-items-center">
                            <span class="avatar avatar-md me-3 bg-dark text-white"><?= icon($m['icon'], 'icon') ?></span>
                            <div>
                                <div class="h3 mb-1"><?= e($m['label']) ?></div>
                                <div class="text-secondary"><?= e($descriptions[$m['path']] ?? '') ?></div>
                            </div>
                        </div>
                    </a>
                </div>
            <?php endforeach; ?>
            <?php if (!$links): ?>
                <div class="col-12"><div class="card"><div class="card-body"><?= empty_state('Nothing to manage', 'Your role has Admin access but no admin sections.', 'lock') ?></div></div></div>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($recent): ?>
        <div class="col-lg-5">
            <div class="card">
                <div class="card-header">
                    <h3 class="card-title"><?= icon('history', 'me-2') ?>Latest activity</h3>
                    <div class="card-actions"><a href="<?= e(url('admin/audit')) ?>">View all</a></div>
                </div>
                <div class="list-group list-group-flush">
                    <?php foreach ($recent as $a): ?>
                        <div class="list-group-item">
                            <div class="d-flex align-items-center">
                                <?= $a['user_id'] ? avatar($a) : '<span class="avatar avatar-sm rounded">' . icon('robot') . '</span>' ?>
                                <div class="ms-2 flex-fill text-truncate">
                                    <span class="fw-medium"><?= e($a['user_id'] ? full_name($a) : 'System') ?></span>
                                    <?= badge($a['action'], admin_action_color($a['action'])) ?>
                                </div>
                                <span class="small text-secondary text-nowrap"><?= e(time_ago($a['created_at'])) ?></span>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>
</div>
