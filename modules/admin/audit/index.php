<?php
defined('APP_ROOT') || exit;
require_perm('admin.audit');
require_once __DIR__ . '/../_lib.php';

page(['title' => 'Audit log', 'subtitle' => 'Every change made in the system, newest first.']);

$valid = fn (string $d): string => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false ? $d : '';
$userId = id_in('user', 'get');
$action = str_in('action', 60, 'get');
$entity = str_in('entity', 60, 'get');
$from = $valid(str_in('from', 10, 'get'));
$to = $valid(str_in('to', 10, 'get'));
$q = trim(str_in('q', 100, 'get'));

$financialEvents = "action NOT IN ('project.payment_add', 'project.payment_delete')";
$where = values_enabled() ? [] : ['a.' . $financialEvents];
$params = [];
if ($userId) {
    $where[] = 'a.user_id = :user';
    $params['user'] = $userId;
}
if ($action !== '') {
    if (str_ends_with($action, '.')) {
        $where[] = 'a.action LIKE :action';
        $params['action'] = addcslashes($action, '%_\\') . '%';
    } else {
        $where[] = 'a.action = :action';
        $params['action'] = $action;
    }
}
if ($entity !== '') {
    $where[] = 'a.entity_type = :entity';
    $params['entity'] = $entity;
}
if ($from !== '') {
    $where[] = 'a.created_at >= :from';
    $params['from'] = $from . ' 00:00:00';
}
if ($to !== '') {
    $where[] = 'a.created_at < :to';
    $params['to'] = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
}
if ($q !== '') {
    $where[] = values_enabled() ? '(a.details LIKE :q1 OR a.ip LIKE :q2 OR a.entity_id = :q3)' : '(a.ip LIKE :q2 OR a.entity_id = :q3)';
    $params += ['q2' => DB::like($q), 'q3' => ctype_digit($q) ? (int) $q : -1];
    if (values_enabled()) {
        $params['q1'] = DB::like($q);
    }
}
$w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$p = paginate(
    "SELECT COUNT(*) FROM audit_log a $w",
    "SELECT a.*, u.first_name, u.last_name, u.color, u.email FROM audit_log a LEFT JOIN users u ON u.id = a.user_id $w ORDER BY a.id DESC",
    $params,
    50
);

$userOptions = [];
foreach (DB::all('SELECT id, first_name, last_name, color, email, deleted_at FROM users ORDER BY first_name, last_name') as $u) {
    $userOptions[$u['id']] = ['label' => full_name($u) . ($u['deleted_at'] ? ' (deleted)' : ''), 'color' => $u['color'] ?: '#066fd1', 'sub' => $u['email']];
}
$actionOptions = [];
foreach (DB::all('SELECT action, COUNT(*) AS n FROM audit_log' . (values_enabled() ? '' : ' WHERE ' . $financialEvents) . ' GROUP BY action ORDER BY action') as $r) {
    $prefix = strstr($r['action'], '.', true);
    if ($prefix !== false && !isset($actionOptions[$prefix . '.'])) {
        $actionOptions[$prefix . '.'] = ['label' => $prefix . '.*', 'sub' => 'All ' . $prefix . ' actions', 'color' => admin_action_color($r['action'])];
    }
    $actionOptions[$r['action']] = ['label' => $r['action'], 'sub' => $r['n'] . ' event' . ($r['n'] == 1 ? '' : 's'), 'color' => admin_action_color($r['action'])];
}
$entityOptions = DB::pairs('SELECT entity_type, entity_type FROM audit_log WHERE entity_type IS NOT NULL GROUP BY entity_type ORDER BY entity_type');
$filtered = $userId || $action !== '' || $entity !== '' || $from !== '' || $to !== '' || $q !== '';
?>
<div class="card">
    <div class="card-header">
        <form method="get" class="row g-2 w-100 align-items-end">
            <div class="col-md-6 col-xl-2"><?= form_select('user', 'User', $userOptions, $userId ?: '', ['empty' => 'Anyone', 'placeholder' => 'Anyone']) ?></div>
            <div class="col-md-6 col-xl-2"><?= form_select('action', 'Action', $actionOptions, $action, ['empty' => 'Any action', 'placeholder' => 'Any action']) ?></div>
            <div class="col-md-4 col-xl-2"><?= form_select('entity', 'Item type', $entityOptions, $entity, ['empty' => 'Any type', 'placeholder' => 'Any type']) ?></div>
            <div class="col-md-4 col-xl-2"><?= form_date('from', 'From', $from) ?></div>
            <div class="col-md-4 col-xl-2"><?= form_date('to', 'To', $to) ?></div>
            <div class="col-md-8 col-xl-2"><?= form_input('q', values_enabled() ? 'Search details' : 'Search IP or item', $q, ['type' => 'search', 'placeholder' => values_enabled() ? 'Text, IP or item #' : 'IP or item #']) ?></div>
            <div class="col-md-4 col-xl-12 mb-3 d-flex gap-2 justify-content-end">
                <?php if ($filtered): ?><a href="<?= e(url('admin/audit')) ?>" class="btn btn-link">Clear</a><?php endif; ?>
                <button type="submit" class="btn btn-primary"><?= icon('filter') ?> Filter</button>
            </div>
        </form>
    </div>
    <?php if (!$p['rows']): ?>
        <div class="card-body"><?= empty_state('No audit events', $filtered ? 'Try different filters.' : 'Changes will appear here as people use the system.', 'history') ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table">
                <thead><tr><th>When</th><th>User</th><th>Action</th><th>Item</th><th>Details</th><th>IP</th></tr></thead>
                <tbody>
                <?php foreach ($p['rows'] as $a):
                    $eid = $a['entity_id'] !== null ? (int) $a['entity_id'] : null;
                    $link = str_ends_with($a['action'], '.delete') ? null : admin_entity_url($a['entity_type'], $eid);
                    $details = null;
                    if (values_enabled() && $a['details'] !== null && $a['details'] !== '') {
                        $decoded = json_decode($a['details'], true);
                        $details = json_last_error() === JSON_ERROR_NONE
                            ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                            : $a['details'];
                    }
                ?>
                    <tr>
                        <td class="text-nowrap" title="<?= e($a['created_at']) ?>"><?= e(fmt_date($a['created_at'], true)) ?><div class="small text-secondary"><?= e(time_ago($a['created_at'])) ?></div></td>
                        <td>
                            <?php if ($a['user_id'] && $a['first_name'] !== null): ?>
                                <a href="<?= e(url('admin/audit', array_filter(['user' => $a['user_id'], 'from' => $from, 'to' => $to]))) ?>" class="d-flex align-items-center text-reset" title="Only this user">
                                    <?= avatar($a, 'xs') ?><span class="ms-2"><?= e(full_name($a)) ?></span>
                                </a>
                            <?php else: ?>
                                <span class="text-secondary"><?= icon('robot') ?> System</span>
                            <?php endif; ?>
                        </td>
                        <td><a href="<?= e(url_with(['action' => $a['action'], 'page' => null])) ?>" class="text-decoration-none"><?= badge($a['action'], admin_action_color($a['action'])) ?></a></td>
                        <td class="text-nowrap">
                            <?php if ($a['entity_type']): ?>
                                <?php $label = e($a['entity_type']) . ($eid ? ' #' . $eid : ''); ?>
                                <?= $link ? '<a href="' . e($link) . '">' . $label . '</a>' : $label ?>
                            <?php else: ?><span class="text-secondary">—</span><?php endif; ?>
                        </td>
                        <td style="max-width:28rem">
                            <?php if ($details !== null): ?>
                                <details>
                                    <summary class="text-secondary small text-truncate"><?= e(mb_strimwidth(preg_replace('/\s+/', ' ', $a['details']), 0, 70, '…')) ?></summary>
                                    <pre class="mt-2 mb-0 small" style="max-height:20rem;white-space:pre-wrap"><?= e($details) ?></pre>
                                </details>
                            <?php else: ?><span class="text-secondary">—</span><?php endif; ?>
                        </td>
                        <td class="text-secondary font-monospace small"><?= e($a['ip'] ?? '') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pagination($p) ?>
    <?php endif; ?>
</div>
