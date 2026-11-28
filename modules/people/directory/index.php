<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$positions = people_positions();
$posFilter = id_in('position', 'get');
if ($posFilter && !isset($positions[$posFilter])) {
    $posFilter = null;
}

$sql = 'SELECT u.id, u.first_name, u.last_name, u.email, u.phone, u.job_title, u.color, u.last_login_at,
               r.name AS role_name, r.color AS role_color
          FROM users u LEFT JOIN roles r ON r.id = u.role_id
         WHERE u.deleted_at IS NULL AND u.is_active = 1';
$params = [];
if ($posFilter) {
    $sql .= ' AND EXISTS (SELECT 1 FROM user_positions up WHERE up.user_id = u.id AND up.position_id = ?)';
    $params[] = $posFilter;
}
$users = DB::all($sql . ' ORDER BY u.first_name, u.last_name', $params);
$userPositions = people_user_positions(array_map(fn ($u) => (int) $u['id'], $users));

$posOptions = ['' => 'All positions'];
foreach ($positions as $p) {
    $posOptions[$p['id']] = ['label' => $p['name'], 'color' => $p['color']];
}

page([
    'title'    => 'Directory',
    'subtitle' => count($users) . ' ' . (count($users) === 1 ? 'person' : 'people'),
    'menu'     => 'directory',
]);
?>
<div class="card mb-3">
    <div class="card-body">
        <div class="row g-2 align-items-center">
            <div class="col-md">
                <div class="input-icon">
                    <span class="input-icon-addon"><?= icon('search') ?></span>
                    <input type="search" class="form-control" placeholder="Search name, title, phone, email, position…" data-filter="[data-person]" aria-label="Search people" autofocus>
                </div>
            </div>
            <div class="col-md-4">
                <form method="get" action="<?= e(url('people/directory')) ?>">
                    <select name="position" class="form-select" data-submit-on-change aria-label="Filter by position">
                        <?php foreach ($posOptions as $v => $o): ?>
                            <option value="<?= e($v) ?>"<?= (string) $v === (string) $posFilter ? ' selected' : '' ?><?= is_array($o) ? ' data-color="' . e($o['color']) . '"' : '' ?>><?= e(is_array($o) ? $o['label'] : $o) ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
            </div>
        </div>
    </div>
</div>

<?php if (!$users): ?>
    <div class="card"><div class="card-body">
        <?= empty_state('Nobody here', $posFilter ? 'No active people hold this position yet.' : 'There are no active users.', 'users', $posFilter ? btn('Clear filter', url('people/directory'), 'x', 'btn-outline-secondary') : '') ?>
    </div></div>
<?php else: ?>
<div class="row row-cards">
    <?php foreach ($users as $u): $c = hex_color($u['color']); ?>
        <div class="col-sm-6 col-lg-4 col-xl-3" data-person>
            <div class="card card-link-pop h-100">
                <div class="card-status-top" style="background-color:<?= $c ?>"></div>
                <div class="card-body p-4 text-center">
                    <a href="<?= e(url('people/directory/' . $u['id'])) ?>" class="text-reset text-decoration-none">
                        <?= str_replace('avatar-xl rounded', 'avatar-xl rounded-circle mb-3', avatar($u, 'xl')) ?>
                        <h3 class="m-0 mb-1"><?= e(full_name($u)) ?></h3>
                    </a>
                    <div class="text-secondary"><?= e($u['job_title'] ?: '—') ?></div>
                    <div class="mt-3">
                        <?= $u['role_name'] ? badge($u['role_name'], $u['role_color'], false) : '' ?>
                    </div>
                    <?php if (!empty($userPositions[$u['id']])): ?>
                        <div class="mt-2 d-flex flex-wrap justify-content-center gap-1">
                            <?php foreach ($userPositions[$u['id']] as $p): ?><?= people_position_badge($p) ?><?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="d-flex">
                    <?php if ($u['email']): ?>
                        <a href="mailto:<?= e($u['email']) ?>" class="card-btn" title="<?= e($u['email']) ?>"><?= icon('mail', 'me-2 text-muted') ?>Email</a>
                    <?php endif; ?>
                    <?php if ($u['phone']): ?>
                        <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $u['phone'])) ?>" class="card-btn" title="<?= e($u['phone']) ?>"><?= icon('phone', 'me-2 text-muted') ?>Call</a>
                    <?php endif; ?>
                    <a href="<?= e(url('people/directory/' . $u['id'])) ?>" class="card-btn"><?= icon('user', 'me-2 text-muted') ?>Profile</a>
                </div>
                <span class="d-none"><?= e($u['email'] . ' ' . $u['phone']) ?></span>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>
